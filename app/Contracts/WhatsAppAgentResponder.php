<?php

namespace App\Contracts;

use App\Models\WhatsAppAgent;
use App\Models\WhatsAppMessage;

interface WhatsAppAgentResponder
{
    /**
     * @param  array<int, array{role:string,content:string}>  $context
     */
    public function reply(WhatsAppAgent $agent, WhatsAppMessage $incoming, array $context): ?string;
}
