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

        $messages = [
            ['role' => 'system', 'content' => $agent->system_prompt ?: 'Você é um atendente virtual objetivo e educado. Responda em português do Brasil, de forma curta e útil.'],
            ...$context,
            ['role' => 'user', 'content' => $incoming->body],
        ];

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken((string) $apiKey)
                ->acceptJson()
                ->timeout(20)
                ->post('/chat/completions', [
                    'model' => $model,
                    'messages' => $messages,
                    'temperature' => 0.4,
                    'max_tokens' => 300,
                ])
                ->throw();

            $content = data_get($response->json(), 'choices.0.message.content');

            return is_string($content) && trim($content) !== '' ? trim($content) : null;
        } catch (Throwable $exception) {
            Log::warning('Falha ao gerar resposta do agente WhatsApp (Groq).', [
                'agent_id' => $agent->id,
                'message_id' => $incoming->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
