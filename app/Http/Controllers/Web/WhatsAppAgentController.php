<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsAppAgent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class WhatsAppAgentController extends Controller
{
    public function edit(): View
    {
        $agent = $this->resolveAgent();

        return view('whatsapp.agent', [
            'agent' => $agent,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', 'in:rules,groq'],
            'is_active' => ['nullable', 'boolean'],
            'system_prompt' => ['nullable', 'string', 'max:5000'],
            'fallback_message' => ['nullable', 'string', 'max:2000'],
            'inactivity_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'cooldown_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
            'context_messages' => ['required', 'integer', 'min:1', 'max:30'],
            'reply_when_no_human_attendance' => ['nullable', 'boolean'],
            'reply_when_human_inactive' => ['nullable', 'boolean'],
            'model' => ['nullable', 'string', 'max:120'],
            'base_url' => ['nullable', 'string', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
        ]);

        $agent = $this->resolveAgent();
        $agent->fill([
            'name' => $data['name'],
            'provider' => $data['provider'],
            'is_active' => $request->boolean('is_active'),
            'system_prompt' => $data['system_prompt'] ?? null,
            'fallback_message' => $data['fallback_message'] ?? null,
            'inactivity_minutes' => $data['inactivity_minutes'],
            'cooldown_seconds' => $data['cooldown_seconds'],
            'context_messages' => $data['context_messages'],
            'reply_when_no_human_attendance' => $request->boolean('reply_when_no_human_attendance'),
            'reply_when_human_inactive' => $request->boolean('reply_when_human_inactive'),
            'model' => $data['model'] ?? null,
            'base_url' => $data['base_url'] ?? null,
        ]);

        if (filled($data['api_key'] ?? null)) {
            $agent->api_key = $data['api_key'];
        }

        $agent->save();

        $user = $this->resolveAgentUser($agent);
        if ($user->name !== $agent->name) {
            $user->forceFill(['name' => $agent->name])->save();
        }

        return redirect()->route('web.whatsapp.agent.edit')->with('status', 'Agente salvo com sucesso.');
    }

    private function resolveAgent(): WhatsAppAgent
    {
        $agent = WhatsAppAgent::query()->orderBy('id')->first();

        if ($agent) {
            return $agent;
        }

        $user = $this->resolveAgentUser();

        return WhatsAppAgent::query()->create([
            'name' => 'Agente IA',
            'type' => WhatsAppAgent::TYPE_SUPPORT,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => true,
            'user_id' => $user->id,
            'inactivity_minutes' => 15,
            'reply_when_no_human_attendance' => true,
            'reply_when_human_inactive' => true,
            'cooldown_seconds' => 60,
            'context_messages' => 10,
            'fallback_message' => 'Olá! Sou o agente virtual. Recebi sua mensagem e vou te ajudar. Se precisar, um atendente humano pode assumir a conversa.',
        ]);
    }

    private function resolveAgentUser(?WhatsAppAgent $agent = null): User
    {
        if ($agent?->user_id) {
            $user = User::query()->find($agent->user_id);
            if ($user) {
                return $user;
            }
        }

        $user = User::query()->firstOrCreate(
            ['email' => 'agente-ia@local.test'],
            [
                'name' => $agent?->name ?: 'Agente IA',
                'password' => Str::random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ]
        );

        if ($agent && (int) $agent->user_id !== (int) $user->id) {
            $agent->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }
}
