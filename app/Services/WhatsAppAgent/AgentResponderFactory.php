<?php

namespace App\Services\WhatsAppAgent;

use App\Contracts\WhatsAppAgentResponder;
use App\Models\WhatsAppAgent;

class AgentResponderFactory
{
    public function make(WhatsAppAgent $agent): WhatsAppAgentResponder
    {
        return match ($agent->provider) {
            WhatsAppAgent::PROVIDER_GROQ => app(GroqResponder::class),
            default => app(RulesResponder::class),
        };
    }
}
