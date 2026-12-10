<?php

namespace App\Services\WhatsAppAgent;

use App\Contracts\WhatsAppAgentResponder;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Str;

class RulesResponder implements WhatsAppAgentResponder
{
    /**
     * @param  array<int, array{role:string,content:string}>  $context
     */
    public function reply(WhatsAppAgent $agent, WhatsAppMessage $incoming, array $context): ?string
    {
        $text = Str::of($incoming->body)->lower()->squish()->toString();

        if ($text === '' || str_starts_with($text, '[')) {
            return $agent->fallback_message ?: 'Recebi sua mensagem! Em instantes um atendente humano vai continuar o atendimento.';
        }

        $rules = collect((array) data_get($agent->config, 'rules', []));

        foreach ($rules as $rule) {
            $keywords = array_filter((array) data_get($rule, 'keywords', []));
            $reply = data_get($rule, 'reply');

            if (! is_string($reply) || trim($reply) === '') {
                continue;
            }

            foreach ($keywords as $keyword) {
                if (is_string($keyword) && $keyword !== '' && str_contains($text, Str::lower($keyword))) {
                    return $reply;
                }
            }
        }

        if ($this->matches($text, ['oi', 'olá', 'ola', 'bom dia', 'boa tarde', 'boa noite', 'opa'])) {
            return $this->greeting($agent);
        }

        if ($this->matches($text, ['preço', 'preco', 'valor', 'orçamento', 'orcamento', 'plano'])) {
            return $agent->fallback_message
                ?: 'Posso ajudar com informações sobre valores e planos. Pode me contar qual serviço você procura? Um atendente humano também pode assumir se precisar.';
        }

        if ($this->matches($text, ['humano', 'atendente', 'pessoa', 'suporte'])) {
            return "Claro! Vou encaminhar você para um atendente humano. Assim que alguém estiver disponível, você será atendido.\n[[HANDOFF_HUMAN: cliente pediu atendente humano]]";
        }

        if ($this->matches($text, ['obrigado', 'obrigada', 'valeu'])) {
            return 'De nada! Se precisar de mais alguma coisa, estou por aqui.';
        }

        return $agent->fallback_message
            ?: 'Olá! Sou o agente virtual do atendimento. Recebi sua mensagem e já vou te ajudar. Se preferir, um atendente humano pode assumir a conversa em instantes.';
    }

    private function greeting(WhatsAppAgent $agent): string
    {
        $name = $agent->name ?: 'Agente virtual';

        return "Olá! Eu sou o {$name}. Como posso ajudar você hoje?";
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function matches(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
