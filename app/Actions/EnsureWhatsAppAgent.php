<?php

namespace App\Actions;

use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Support\ProspectingSettings;
use Illuminate\Support\Str;

/**
 * Creates the singleton agent row for a type together with the user that
 * appears as the sender in the conversation history.
 */
final class EnsureWhatsAppAgent
{
    public function handle(string $type): WhatsAppAgent
    {
        $agent = WhatsAppAgent::query()
            ->where('type', $type)
            ->orderBy('id')
            ->first();

        if ($agent) {
            return $agent;
        }

        $user = $this->userFor($type);
        $isProspecting = $type === WhatsAppAgent::TYPE_PROSPECTING;

        return WhatsAppAgent::query()->create([
            'name' => $isProspecting ? 'Leo' : 'Agente IA',
            'type' => $type,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => ! $isProspecting,
            'user_id' => $user->id,
            'inactivity_minutes' => 15,
            'reply_when_no_human_attendance' => true,
            'reply_when_human_inactive' => true,
            'cooldown_seconds' => 60,
            'context_messages' => 10,
            'fallback_message' => $isProspecting
                ? 'Posso te ajudar com qual dos nossos serviços?'
                : 'Olá! Sou o agente virtual. Recebi sua mensagem e vou te ajudar. Se precisar, um atendente humano pode assumir a conversa.',
            'config' => $isProspecting ? ProspectingSettings::normalize([]) : null,
        ]);
    }

    public function syncUser(WhatsAppAgent $agent): User
    {
        if ($agent->user_id) {
            $user = User::query()->find($agent->user_id);

            if ($user) {
                if ($user->name !== $agent->name) {
                    $user->forceFill(['name' => $agent->name])->save();
                }

                return $user;
            }
        }

        $user = $this->userFor($agent->type ?: WhatsAppAgent::TYPE_SUPPORT, $agent->name);

        if ((int) $agent->user_id !== (int) $user->id) {
            $agent->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }

    private function userFor(string $type, ?string $name = null): User
    {
        $isProspecting = $type === WhatsAppAgent::TYPE_PROSPECTING;

        $user = User::query()->firstOrCreate(
            ['email' => $isProspecting ? 'prospeccao-ia@local.test' : 'agente-ia@local.test'],
            [
                'name' => $name ?: ($isProspecting ? 'Leo' : 'Agente IA'),
                'password' => Str::random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ],
        );

        if ($name && $user->name !== $name) {
            $user->forceFill(['name' => $name])->save();
        }

        return $user;
    }
}
