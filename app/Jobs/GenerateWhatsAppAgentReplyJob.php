<?php

namespace App\Jobs;

use App\Actions\SendWhatsAppMessage;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppProspect;
use App\Notifications\WhatsAppHumanHandoffRequested;
use App\Services\WhatsAppAgent\AgentResponderFactory;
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
use Throwable;

class GenerateWhatsAppAgentReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $messageId) {}

    public function handle(AgentResponderFactory $factory, SendWhatsAppMessage $sender): void
    {
        $incoming = WhatsAppMessage::query()
            ->with(['contact', 'instance'])
            ->find($this->messageId);

        if (! $incoming
            || $incoming->direction !== WhatsAppMessage::DIRECTION_INBOUND
            || $incoming->trashed()) {
            return;
        }

        $agent = WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_SUPPORT);

        if (! $agent) {
            return;
        }

        // Leo owns active prospect conversations. Iris must not intrude.
        if ($this->isProspectOwnedByLeo($incoming)) {
            return;
        }

        $lock = Cache::lock("whatsapp-agent-reply:{$incoming->id}", 120);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->alreadyReplied($incoming)) {
                return;
            }

            $agentUser = $this->resolveAgentUser($agent);

            if (! $this->shouldReply($incoming, $agent, $agentUser)) {
                return;
            }

            if ($this->isOnCooldown($incoming, $agent, $agentUser)) {
                return;
            }

            $context = $this->buildContext($incoming, $agent);
            $replyAgent = $this->withProspectingHandoff($agent, $incoming);
            $reply = $factory->make($replyAgent)->reply($replyAgent, $incoming, $context);

            if (! is_string($reply) || trim($reply) === '') {
                $reply = $agent->fallback_message;
            }

            if (! is_string($reply) || trim($reply) === '') {
                return;
            }

            $humanHandoff = $this->parseHumanHandoff((string) $reply);
            $messageBody = trim((string) $humanHandoff['message']);

            if ($messageBody === '') {
                $messageBody = trim((string) ($agent->fallback_message ?? ''));
            }

            if ($messageBody === '') {
                return;
            }

            $message = $sender->handle(
                $incoming->contact,
                $messageBody,
                $agentUser,
                $incoming->instance,
            );

            $metadata = array_merge($message->metadata ?? [], [
                'source' => 'ai_agent',
                'agent_id' => $agent->id,
                'reply_to_message_id' => $incoming->id,
            ]);

            if ($humanHandoff['requested']) {
                $metadata['kind'] = 'human_handoff';
                $metadata['handoff_summary'] = $humanHandoff['summary'];
            }

            $message->forceFill(['metadata' => $metadata])->save();

            if ($humanHandoff['requested']) {
                $this->requestHumanHandoff($incoming, $agentUser, $humanHandoff['summary'], $messageBody);
            }
        } catch (Throwable $exception) {
            Log::warning('Falha ao gerar resposta automática do WhatsApp.', [
                'message_id' => $incoming->id,
                'agent_id' => $agent->id ?? null,
                'error' => $exception->getMessage(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * When a prospecting lead is handed to support, give Iris context so she
     * continues naturally without re-introducing herself.
     */
    private function withProspectingHandoff(WhatsAppAgent $agent, WhatsAppMessage $incoming): WhatsAppAgent
    {
        $prospect = WhatsAppProspect::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->whereIn('status', [WhatsAppProspect::STATUS_REPLIED, WhatsAppProspect::STATUS_HANDED_OFF])
            ->whereNotNull('last_inbound_at')
            ->latest('id')
            ->first();

        if (! $prospect) {
            return $agent;
        }

        $note = 'Contexto interno: esta conversa começou com uma abordagem de prospecção enviada pela empresa (Leo). '
            .'O lead foi encaminhado para você (Iris). Continue a partir do que já foi conversado, sem se reapresentar como se fosse o primeiro contato.';

        $products = data_get($prospect->metadata, 'handoff_products');
        if (is_array($products) && $products !== []) {
            $note .= ' Interesse específico informado: '.implode(', ', array_map('strval', $products)).'.';
        }

        $summary = data_get($prospect->metadata, 'handoff_summary');
        if (is_string($summary) && trim($summary) !== '') {
            $note .= ' Resumo: '.trim($summary);
        }

        $reason = data_get($prospect->metadata, 'handoff_reason');
        if ($reason === 'timeout') {
            $note .= ' O cliente ficou sem responder por um tempo e retomou agora; responda com contexto e objetividade.';
        }

        $replyAgent = clone $agent;
        $replyAgent->system_prompt = trim(($replyAgent->system_prompt ? $replyAgent->system_prompt."\n\n" : '').$note);

        return $replyAgent;
    }

    private function isProspectOwnedByLeo(WhatsAppMessage $incoming): bool
    {
        return WhatsAppProspect::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('status', WhatsAppProspect::STATUS_ACTIVE)
            ->whereNotNull('last_inbound_at')
            ->exists();
    }

    private function alreadyReplied(WhatsAppMessage $incoming): bool
    {
        return WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('metadata->reply_to_message_id', $incoming->id)
            ->exists();
    }

    private function shouldReply(WhatsAppMessage $incoming, WhatsAppAgent $agent, User $agentUser): bool
    {
        $pendingHuman = WhatsAppAttendance::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->pendingHuman()
            ->latest('id')
            ->exists();

        if ($pendingHuman) {
            return false;
        }

        $openAttendance = WhatsAppAttendance::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->open()
            ->latest('id')
            ->first();

        if (! $openAttendance) {
            return (bool) $agent->reply_when_no_human_attendance;
        }

        // Attendance handled by the agent itself does not block the agent.
        if ((int) $openAttendance->operator_id === (int) $agentUser->id) {
            return true;
        }

        if (! $agent->reply_when_human_inactive) {
            return false;
        }

        $lastHumanOutbound = WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $agentUser->id)
            ->latest('id')
            ->first();

        $lastActivity = $lastHumanOutbound?->sent_at
            ?? $lastHumanOutbound?->created_at
            ?? $openAttendance->started_at
            ?? $openAttendance->created_at;

        $inactiveFor = $lastActivity instanceof Carbon
            ? $lastActivity->diffInMinutes(now())
            : null;

        if ($inactiveFor === null || $inactiveFor < (int) $agent->inactivity_minutes) {
            return false;
        }

        DB::transaction(function () use ($openAttendance): void {
            $fresh = WhatsAppAttendance::query()->whereKey($openAttendance->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== WhatsAppAttendance::STATUS_OPEN) {
                return;
            }

            $fresh->update([
                'status' => WhatsAppAttendance::STATUS_CLOSED,
                'ended_at' => now(),
                'outcome_notes' => trim(($fresh->outcome_notes ? $fresh->outcome_notes."\n" : '').'Encerrado automaticamente por inatividade para retomada do agente.'),
            ]);
        });

        return true;
    }

    private function isOnCooldown(WhatsAppMessage $incoming, WhatsAppAgent $agent, User $agentUser): bool
    {
        $cooldown = (int) $agent->cooldown_seconds;

        if ($cooldown <= 0) {
            return false;
        }

        $lastAgentReply = WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('user_id', $agentUser->id)
            ->latest('id')
            ->first();

        if (! $lastAgentReply) {
            return false;
        }

        $sentAt = $lastAgentReply->sent_at ?? $lastAgentReply->created_at;

        return $sentAt instanceof Carbon && $sentAt->diffInSeconds(now()) < $cooldown;
    }

    /**
     * @return array<int, array{role:string,content:string}>
     */
    private function buildContext(WhatsAppMessage $incoming, WhatsAppAgent $agent): array
    {
        $limit = max(1, min((int) $agent->context_messages, 30));

        $messages = WhatsAppMessage::query()
            ->where('contact_id', $incoming->contact_id)
            ->where('whatsapp_instance_id', $incoming->whatsapp_instance_id)
            ->where('id', '<', $incoming->id)
            ->latest('id')
            ->limit($limit)
            ->get(['direction', 'body'])
            ->reverse()
            ->values();

        return $messages->map(function (WhatsAppMessage $message): array {
            return [
                'role' => $message->direction === WhatsAppMessage::DIRECTION_INBOUND ? 'user' : 'assistant',
                'content' => (string) $message->body,
            ];
        })->all();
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

    private function requestHumanHandoff(WhatsAppMessage $incoming, User $agentUser, ?string $summary, string $messageBody): void
    {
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

            $contactName = trim((string) ($incoming->contact?->name ?? ''));
            $preview = trim((string) ($incoming->body ?? ''));

            return WhatsAppAttendance::query()->create([
                'contact_id' => $incoming->contact_id,
                'whatsapp_instance_id' => $incoming->whatsapp_instance_id,
                'operator_id' => null,
                'assigned_by_id' => null,
                'status' => WhatsAppAttendance::STATUS_PENDING_HUMAN,
                'started_at' => now(),
                'outcome_notes' => $summary ?: 'Cliente solicitou atendimento humano.',
                'metadata' => [
                    'reason' => 'human_handoff_requested',
                    'summary' => $summary,
                    'preview' => mb_substr($preview, 0, 500),
                    'last_inbound_message_id' => $incoming->id,
                    'agent_user_id' => $agentUser->id,
                    'contact_name' => $contactName !== '' ? $contactName : null,
                    'handoff_message' => mb_substr($messageBody, 0, 500),
                ],
            ]);
        });

        if (! $attendance) {
            return;
        }

        $recipients = User::query()
            ->where('is_active', true)
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new WhatsAppHumanHandoffRequested($attendance->id));
        }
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
            ['email' => 'agente-ia@local.test'],
            [
                'name' => $agent->name ?: 'Agente IA',
                'password' => str()->random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ]
        );

        if ($user->name !== $agent->name && filled($agent->name)) {
            $user->forceFill(['name' => $agent->name])->save();
        }

        if ((int) $agent->user_id !== (int) $user->id) {
            $agent->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }
}
