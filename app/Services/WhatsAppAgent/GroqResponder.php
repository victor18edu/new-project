<?php

namespace App\Services\WhatsAppAgent;

use App\Contracts\WhatsAppAgentResponder;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GroqResponder implements WhatsAppAgentResponder
{
    public function __construct(private readonly ServiceCatalogPromptBuilder $catalog = new ServiceCatalogPromptBuilder) {}

    /**
     * @param  array<int, array{role:string,content:string}>  $context
     */
    public function reply(WhatsAppAgent $agent, WhatsAppMessage $incoming, array $context): ?string
    {
        $apiKey = $agent->api_key ?: config('services.groq.key');

        if (blank($apiKey)) {
            return null;
        }

        $baseUrl = rtrim((string) ($agent->base_url ?: config('services.groq.base_url', 'https://api.groq.com/openai/v1')), '/');
        $model = $agent->model ?: config('services.groq.model', 'llama-3.1-8b-instant');

        $systemPrompt = trim((string) ($agent->system_prompt ?: 'Você é um atendente virtual objetivo e educado. Responda em português do Brasil, de forma curta e útil.'));
        $systemPrompt .= "\n\n".$this->catalog->build();

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ...$context,
            ['role' => 'user', 'content' => $incoming->body],
        ];

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken((string) $apiKey)
                ->acceptJson()
                ->timeout(25)
                ->post('/chat/completions', [
                    'model' => $model,
                    'messages' => $messages,
                    'temperature' => 0.4,
                    'max_tokens' => 800,
                ]);

            if (! $response->successful()) {
                Log::warning('Falha na resposta do agente Groq.', [
                    'agent_id' => $agent->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return null;
            }

            $content = data_get($response->json(), 'choices.0.message.content');
            $finishReason = data_get($response->json(), 'choices.0.finish_reason');

            if (! is_string($content) || trim($content) === '') {
                Log::warning('Resposta vazia do agente Groq.', [
                    'agent_id' => $agent->id,
                    'model' => $model,
                    'finish_reason' => $finishReason,
                ]);

                return null;
            }

            if ($finishReason === 'length') {
                Log::warning('Resposta do agente Groq foi truncada por limite de tokens.', [
                    'agent_id' => $agent->id,
                    'model' => $model,
                    'finish_reason' => $finishReason,
                ]);
            }

            return trim($content);
        } catch (Throwable $exception) {
            Log::warning('Erro ao chamar Groq.', [
                'agent_id' => $agent->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}