<?php

namespace App\Services\WhatsAppAgent;

use App\Models\Contact;
use App\Models\WhatsAppAgent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Generates a single personalized first-contact message. Follow-ups always use
 * the configured template, so one campaign costs at most one LLM call per lead.
 */
class ProspectingMessageGenerator
{
    public function __construct(private readonly ServiceCatalogPromptBuilder $catalog = new ServiceCatalogPromptBuilder) {}

    public function generate(WhatsAppAgent $agent, Contact $contact, string $baseMessage): ?string
    {
        $supportAgent = WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_SUPPORT);

        $apiKey = $agent->api_key ?: $supportAgent?->api_key ?: config('services.groq.key');
        $model = $agent->model ?: $supportAgent?->model ?: config('services.groq.model');
        $baseUrl = rtrim((string) ($agent->base_url ?: $supportAgent?->base_url ?: config('services.groq.base_url', 'https://api.groq.com/openai/v1')), '/');

        if (blank($apiKey) || blank($model)) {
            return null;
        }

        $contact->loadMissing('company');

        $system = trim((string) ($agent->system_prompt ?: $this->defaultSystemPrompt()));
        $system .= "\n\n".$this->catalog->build();

        $user = implode("\n", [
            'Dados do lead:',
            'Nome: '.($contact->name ?: 'não informado'),
            'Empresa: '.($contact->company?->trade_name ?? $contact->company?->corporate_name ?? 'não informada'),
            'Cidade: '.($contact->company?->city ?? 'não informada'),
            'Responsável: '.($contact->assignedUser?->name ?? 'não informado'),
            '',
            'Mensagem base (use como referência):',
            $baseMessage,
            '',
            'Gere apenas o texto final da mensagem.',
        ]);

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken((string) $apiKey)
                ->acceptJson()
                ->timeout(25)
                ->post('/chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                    'temperature' => 0.6,
                    'max_tokens' => 350,
                ])
                ->throw();

            $content = data_get($response->json(), 'choices.0.message.content');

            if (! is_string($content)) {
                return null;
            }

            $content = trim($content, " \t\n\r\0\x0B\"'");

            return $content !== '' ? mb_substr($content, 0, 2000) : null;
        } catch (Throwable $exception) {
            Log::warning('Falha ao gerar mensagem de prospecção com IA.', [
                'agent_id' => $agent->id,
                'contact_id' => $contact->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function defaultSystemPrompt(): string
    {
        return implode("\n", [
            'Você escreve mensagens curtas de prospecção comercial pelo WhatsApp, em português do Brasil.',
            'Use apenas os dados do lead e o catálogo cadastrado fornecido pelo sistema.',
            'Não invente serviços, preços, prazos, resultados, funcionalidades ou condições.',
            'Não mencione serviços que não estejam no catálogo.',
            'Seja humano e natural, sem markdown, sem listas e sem aspas.',
            'Máximo de 2 parágrafos curtos. Responda apenas com o texto final da mensagem.',
        ]);
    }
}
