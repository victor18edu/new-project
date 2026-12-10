<?php

namespace App\Jobs;

use App\Actions\SendWhatsAppMessage;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppProspect;
use App\Services\WhatsAppAgent\AgentResponderFactory;
use App\Services\WhatsAppAgent\ProspectingReplyParser;
use App\Support\ProspectingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use App\Notifications\WhatsAppHumanHandoffRequested;
use Throwable;

class GenerateWhatsAppProspectingReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $messageId) {}

    public function handle(AgentResponderFactory $factory, SendWhatsAppMessage $sender, ProspectingReplyParser $parser): void
    {
        $incoming = WhatsAppMessage::query()
            ->with(['contact.company', 'contact.assignedUser', 'instance'])
            ->find($this->messageId);

        if (! $incoming || $incoming->direction !== WhatsAppMessage::DIRECTION_INBOUND || $incoming->trashed()) {
            return;
        }

        $prospect = WhatsAppProspect::query()
            ->with(['agent', 'contact.company', 'contact.assignedUser', 'instance'])
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('status', WhatsAppProspect::STATUS_ACTIVE)
            ->latest('id')
            ->first();

        if (! $prospect || $prospect->opted_out_at !== null) {
            return;
        }

        if ($this->hasBlockingHumanAttendance($incoming)) {
            return;
        }

        $agent = $prospect->agent ?: WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_PROSPECTING);
        if (! $agent) {
            return;
        }

        $settings = ProspectingSettings::fromAgent($agent);
        $now = $incoming->sent_at ?? now();
        $lastInbound = $prospect->last_inbound_at;

        // Safety: if timeout expired, hand to Iris (no proactive message).
        if ($lastInbound !== null && $settings->businessMinutesElapsed($lastInbound, $now) >= 120) {
            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_HANDED_OFF,
                'next_send_at' => null,
                'metadata' => array_merge($prospect->metadata ?? [], [
                    'handoff_reason' => 'timeout',
                    'handoff_at' => now()->toIso8601String(),
                ]),
            ])->save();

            GenerateWhatsAppAgentReplyJob::dispatch($incoming->id);

            return;
        }

        $lock = Cache::lock("whatsapp-prospect-reply:{$incoming->id}", 120);
        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->alreadyReplied($incoming, 'prospecting_agent')) {
                return;
            }

            $agentUser = $this->resolveAgentUser($agent);
            $context = $this->buildContext($incoming, 12);
            $replyAgent = $this->withHandoffInstructions($agent, $incoming, $prospect);

            $reply = $factory->make($replyAgent)->reply($replyAgent, $incoming, $context);

            if (! is_string($reply) || trim($reply) === '') {
                $reply = $this->fallbackReply($incoming);
            }

            $humanHandoff = $this->parseHumanHandoff((string) $reply);
            if ($humanHandoff['requested']) {
                $this->handleHumanHandoff($prospect, $incoming, $agentUser, $sender, $humanHandoff['message'], $humanHandoff['summary']);
                return;
            }

            $parsed = $parser->parse($reply);
            $messageBody = trim($parsed['message']);

            if ($messageBody === '') {
                $messageBody = $this->fallbackReply($incoming);
                $parsed['handoff'] = false;
                $parsed['products'] = [];
            }

            if ($parsed['handoff']) {
                $this->handleHandoff($prospect, $incoming, $agent, $agentUser, $sender, $factory, $context, $messageBody, $parsed);
                return;
            }

            $sent = $sender->handle(
                $incoming->contact,
                trim($messageBody),
                $agentUser,
                $incoming->instance,
            );

            $sent->forceFill([
                'metadata' => array_merge($sent->metadata ?? [], [
                    'source' => 'prospecting_agent',
                    'agent_id' => $agent->id,
                    'prospect_id' => $prospect->id,
                    'reply_to_message_id' => $incoming->id,
                ]),
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('Falha ao gerar resposta do agente de prospecção.', [
                'message_id' => $incoming->id,
                'prospect_id' => $prospect->id ?? null,
                'error' => $exception->getMessage(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array{handoff:bool,products:list<string>,summary:?string,message:string} $parsed
     * @param array<int, array{role:string,content:string}> $context
     */
    private function handleHandoff(
        WhatsAppProspect $prospect,
        WhatsAppMessage $incoming,
        WhatsAppAgent $prospectingAgent,
        User $prospectingUser,
        SendWhatsAppMessage $sender,
        AgentResponderFactory $factory,
        array $context,
        string $leoMessage,
        array $parsed,
    ): void {
        // 1) Leo pass-over message to client.
        $sentLeo = $sender->handle(
            $incoming->contact,
            trim($leoMessage),
            $prospectingUser,
            $incoming->instance,
        );
        $sentLeo->forceFill([
            'metadata' => array_merge($sentLeo->metadata ?? [], [
                'source' => 'prospecting_agent',
                'agent_id' => $prospectingAgent->id,
                'prospect_id' => $prospect->id,
                'reply_to_message_id' => $incoming->id,
                'kind' => 'handoff_passover',
            ]),
        ])->save();

        $prospect->forceFill([
            'status' => WhatsAppProspect::STATUS_HANDED_OFF,
            'next_send_at' => null,
            'error' => null,
            'metadata' => array_merge($prospect->metadata ?? [], [
                'handoff_reason' => 'product_interest',
                'handoff_at' => now()->toIso8601String(),
                'handoff_products' => array_values($parsed['products']),
                'handoff_summary' => $parsed['summary'],
            ]),
        ])->save();

        // 2) Iris automatic first message with context.
        $supportAgent = WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_SUPPORT);
        if (! $supportAgent) {
            return;
        }

        $supportUser = $this->resolveSupportUser($supportAgent);
        $supportContext = $context;
        $supportContext[] = ['role' => 'user', 'content' => (string) $incoming->body];
        $supportContext[] = ['role' => 'assistant', 'content' => trim($leoMessage)];

        $handoffNote = 'Contexto interno: o lead veio da prospecção (Leo). Leo já se despediu e passou o atendimento para você (Iris). '
            .'Envie agora uma primeira mensagem curta se apresentando como Iris (assistente virtual de atendimento) e continue o atendimento. '
            .'Não se reapresente como se fosse o primeiro contato do cliente com a empresa; deixe claro que você vai dar continuidade. '
            .'Interesse específico do cliente: '.implode(', ', $parsed['products']).'. ';
        if (is_string($parsed['summary']) && trim($parsed['summary']) !== '') {
            $handoffNote .= 'Resumo: '.trim($parsed['summary']).'. ';
        }
        $handoffNote .= 'Pergunte se ele tem alguma dúvida ou se podemos continuar com o atendimento. Não invente informações.';

        $irisAgent = clone $supportAgent;
        $irisAgent->system_prompt = trim((string) ($supportAgent->system_prompt ?: ''))."\n\n".$handoffNote;

        $irisReply = $factory->make($irisAgent)->reply($irisAgent, $incoming, $supportContext);

        if (! is_string($irisReply) || trim($irisReply) === '') {
            $productText = implode(', ', $parsed['products']);
            $irisReply = "Olá! Sou a Iris, assistente virtual de atendimento. Vi que você tem interesse em {$productText}. Tem alguma dúvida ou podemos continuar com o atendimento?";
        }

        $sentIris = $sender->handle(
            $incoming->contact,
            trim($irisReply),
            $supportUser,
            $incoming->instance,
        );

        $sentIris->forceFill([
            'metadata' => array_merge($sentIris->metadata ?? [], [
                'source' => 'ai_agent',
                'agent_id' => $supportAgent->id,
                'prospect_id' => $prospect->id,
                'reply_to_message_id' => $incoming->id,
                'kind' => 'handoff_intro',
            ]),
        ])->save();
    }

    private function withHandoffInstructions(WhatsAppAgent $agent, WhatsAppMessage $incoming, WhatsAppProspect $prospect): WhatsAppAgent
    {
        $name = $incoming->contact?->name ?: 'cliente';
        $custom = trim((string) ($agent->system_prompt ?? ''));

        $base = implode("\n", [
            'Você é Leo, assistente de prospecção da Evolution no WhatsApp (PT-BR, tom humano e profissional).',
            'Você já enviou a primeira mensagem e o cliente respondeu. Seu papel agora é conversar, entender a necessidade e apresentar os serviços/produtos do catálogo cadastrado.',
            '',
            'Regras:',
            '- Responda em português do Brasil, curto, natural, sem markdown e sem listas longas.',
            '- Use SOMENTE informações do catálogo cadastrado. Não invente preços, prazos, funcionalidades, resultados ou condições.',
            '- NUNCA informe preço, valor, custo ou forma de pagamento a menos que o cliente peça explicitamente (ex.: "quanto custa", "qual o valor", "preço").',
            '- Na primeira resposta do cliente, cumprimente de forma natural e conduza a conversa para os serviços do catálogo (cite os nomes dos serviços cadastrados de forma simples).',
            '- Se o cliente responder de forma genérica ("oi", "fala comigo", "quero um desses", "estou interessado"), continue a conversa e pergunte qual produto/serviço específico faz mais sentido para ele.',
            '- Perguntas/dúvidas ("como é?", "como funciona?", "me explica", "quero saber mais") NÃO são handoff. Responda a dúvida e continue com o Leo.',
            '- Quando explicar serviços, use apenas nome/descrição que existirem no catálogo (e preço só se o cliente pedir explicitamente).',
            '- Só faça handoff quando o cliente demonstrar intenção explícita de contratar/avançar/fechar/comprar um ou mais produtos/serviços ESPECÍFICOS do catálogo.',
            '- Quando houver handoff, a mensagem visível deve avisar claramente que vai passar para a Iris. Sem essa frase de passagem, não faça handoff.',
            '- Formato de handoff (obrigatório quando for encaminhar):',
            '  <mensagem curta dizendo que vai passar para a Iris>',
            '  [[HANDOFF_PRODUCTS: Nome exato do produto 1 | Nome exato do produto 2]]',
            '  [[HANDOFF_SUMMARY: resumo curto do interesse e necessidade]]',
            '- Não use os marcadores se ainda não houver produto específico confirmado ou se o cliente só estiver tirando dúvidas.',
            '- Nunca responda assuntos fora do escopo comercial/catálogo.',
            "Nome do cliente: {$name}.",
        ]);

        if ($custom !== '') {
            $base .= "\n\n# ORIENTAÇÃO ADICIONAL DO OPERADOR (use apenas se não conflitar com as regras acima)\n".$custom;
        }

        $clone = clone $agent;
        $clone->system_prompt = $base;

        // Fallback: use Groq credentials/config from support/global when prospecting agent has none.
        $support = WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_SUPPORT);
        $apiKey = $clone->api_key ?: $support?->api_key ?: config('services.groq.key');
        $model = $clone->model ?: $support?->model ?: config('services.groq.model');
        $baseUrl = $clone->base_url ?: $support?->base_url ?: config('services.groq.base_url');

        if ($clone->provider !== WhatsAppAgent::PROVIDER_GROQ && filled($apiKey)) {
            $clone->provider = WhatsAppAgent::PROVIDER_GROQ;
        }

        if (blank($clone->api_key) && filled($apiKey)) {
            $clone->api_key = $apiKey;
        }
        if (blank($clone->model) && filled($model)) {
            $clone->model = $model;
        }
        if (blank($clone->base_url) && filled($baseUrl)) {
            $clone->base_url = $baseUrl;
        }

        return $clone;
    }

    private function fallbackReply(WhatsAppMessage $incoming): string
    {
        $name = trim((string) ($incoming->contact?->name ?? ''));
        $first = $name !== '' ? explode(' ', $name)[0] : '';

        return $first !== ''
            ? "Oi, {$first}! Posso te ajudar com qual dos nossos serviços?"
            : 'Oi! Posso te ajudar com qual dos nossos serviços?';
    }

    private function alreadyReplied(WhatsAppMessage $incoming, string $source): bool
    {
        return WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('metadata->reply_to_message_id', $incoming->id)
            ->where('metadata->source', $source)
            ->exists();
    }

    /**
     * @return array<int, array{role:string,content:string}>
     */
    private function buildContext(WhatsAppMessage $incoming, int $limit): array
    {
        $messages = WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('id', '<=', $incoming->id)
            ->latest('id')
            ->limit(max(1, min($limit, 30)))
            ->get(['direction', 'body'])
            ->reverse()
            ->values();

        return $messages->map(fn (WhatsAppMessage $message): array => [
            'role' => $message->direction === WhatsAppMessage::DIRECTION_INBOUND ? 'user' : 'assistant',
            'content' => (string) $message->body,
        ])->all();
    }

    private function resolveAgentUser(WhatsAppAgent $agent): User
    {
        if ($agent->user_id) {
            $user = User::query()->find($agent->user_id);
            if ($user) {
                return $user;
            }
        }

        $user = User::query()->firstOrCreate(
            ['email' => 'prospeccao-ia@local.test'],
            [
                'name' => $agent->name ?: 'Leo',
                'password' => str()->random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ]
        );

        if ((int) $agent->user_id !== (int) $user->id) {
            $agent->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }

    /**
     * @return array{requested:bool,summary:?string,message:string}
     */
    private function parseHumanHandoff(string $content): array
    {
        $summary = null;
        $requested = false;

        if (preg_match('/\[\[HANDOFF_HUMAN(?::\s*(.*?))?\]\]/is', $content, $m)) {
            $requested = true;
            $summary = isset($m[1]) ? trim($m[1]) : null;
            $summary = $summary !== '' ? mb_substr($summary, 0, 500) : null;
            $content = str_replace($m[0], '', $content);
        }

        $content = preg_replace('/\[\[HANDOFF_HUMAN[^\]]*\]\]/i', '', $content) ?? $content;

        return [
            'requested' => $requested,
            'summary' => $summary,
            'message' => trim($content),
        ];
    }

    private function handleHumanHandoff(
        WhatsAppProspect $prospect,
        WhatsAppMessage $incoming,
        User $agentUser,
        SendWhatsAppMessage $sender,
        string $messageBody,
        ?string $summary,
    ): void {
        $messageBody = trim($messageBody);
        if ($messageBody === '') {
            $messageBody = 'Vou te encaminhar para um atendente humano. Já sinalizei sua conversa por aqui.';
        }

        $sent = $sender->handle($incoming->contact, $messageBody, $agentUser, $incoming->instance);
        $sent->forceFill([
            'metadata' => array_merge($sent->metadata ?? [], [
                'source' => 'prospecting_agent',
                'agent_id' => $prospect->agent_id,
                'prospect_id' => $prospect->id,
                'reply_to_message_id' => $incoming->id,
                'kind' => 'human_handoff',
                'handoff_summary' => $summary,
            ]),
        ])->save();

        $attendance = DB::transaction(function () use ($incoming, $agentUser, $summary, $messageBody): ?WhatsAppAttendance {
            $existing = WhatsAppAttendance::query()
                ->where('contact_id', $incoming->contact_id)
                ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
                ->blockingAgent()
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($existing) {
                return null;
            }

            return WhatsAppAttendance::query()->create([
                'contact_id' => $incoming->contact_id,
                'whatsapp_instance_id' => $incoming->whatsapp_instance_id,
                'operator_id' => null,
                'assigned_by_id' => null,
                'status' => WhatsAppAttendance::STATUS_PENDING_HUMAN,
                'started_at' => now(),
                'outcome_notes' => $summary ?: 'Cliente solicitou atendimento humano durante prospecção.',
                'metadata' => [
                    'reason' => 'human_handoff_requested',
                    'summary' => $summary,
                    'preview' => mb_substr(trim((string) ($incoming->body ?? '')), 0, 500),
                    'last_inbound_message_id' => $incoming->id,
                    'agent_user_id' => $agentUser->id,
                    'handoff_message' => mb_substr($messageBody, 0, 500),
                ],
            ]);
        });

        $prospect->forceFill([
            'status' => WhatsAppProspect::STATUS_HANDED_OFF,
            'next_send_at' => null,
            'error' => null,
            'metadata' => array_merge($prospect->metadata ?? [], [
                'handoff_reason' => 'human_requested',
                'handoff_at' => now()->toIso8601String(),
                'handoff_summary' => $summary,
            ]),
        ])->save();

        if (! $attendance) {
            return;
        }

        $recipients = User::query()->where('is_active', true)->get();
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new WhatsAppHumanHandoffRequested($attendance->id));
        }
    }

    private function hasBlockingHumanAttendance(WhatsAppMessage $incoming): bool
    {
        return WhatsAppAttendance::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->blockingAgent()
            ->exists();
    }

    private function resolveSupportUser(WhatsAppAgent $agent): User
    {
        if ($agent->user_id) {
            $user = User::query()->find($agent->user_id);
            if ($user) {
                return $user;
            }
        }

        $user = User::query()->firstOrCreate(
            ['email' => 'agente-ia@local.test'],
            [
                'name' => $agent->name ?: 'Iris',
                'password' => str()->random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ]
        );

        if ((int) $agent->user_id !== (int) $user->id) {
            $agent->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }
}
