<?php

namespace App\Http\Controllers\Web;

use App\Actions\EnsureWhatsAppAgent;
use App\Http\Controllers\Controller;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppInstance;
use App\Support\ProspectingSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class WhatsAppAgentController extends Controller
{
    public function __construct(private readonly EnsureWhatsAppAgent $agents) {}

    public function edit(): View
    {
        Gate::authorize('manage-whatsapp-agents');

        $agent = $this->agents->handle(WhatsAppAgent::TYPE_SUPPORT);

        return view('whatsapp.agent', [
            'agent' => $agent,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-agents');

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

        $agent = $this->agents->handle(WhatsAppAgent::TYPE_SUPPORT);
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
        $this->agents->syncUser($agent);

        return redirect()->route('web.whatsapp.agent.edit')->with('status', 'Agente salvo com sucesso.');
    }

    public function editProspecting(): View
    {
        Gate::authorize('manage-whatsapp-agents');

        $agent = $this->agents->handle(WhatsAppAgent::TYPE_PROSPECTING);

        return view('whatsapp.prospecting-agent', [
            'agent' => $agent,
            'settings' => ProspectingSettings::fromAgent($agent),
            'instances' => WhatsAppInstance::query()
                ->where('is_active', true)
                ->orderBy('label')
                ->orderBy('id')
                ->get(['id', 'name', 'label']),
        ]);
    }

    public function updateProspecting(Request $request): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-agents');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', 'in:rules,groq'],
            'is_active' => ['nullable', 'boolean'],
            'system_prompt' => ['nullable', 'string', 'max:5000'],
            'fallback_message' => ['nullable', 'string', 'max:2000'],
            'cooldown_seconds' => ['required', 'integer', 'min:0', 'max:3600'],
            'context_messages' => ['required', 'integer', 'min:1', 'max:30'],
            'model' => ['nullable', 'string', 'max:120'],
            'base_url' => ['nullable', 'string', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'instance_id' => ['nullable', 'integer', 'exists:whatsapp_instances,id'],
            'first_message' => ['required', 'string', 'max:2000'],
            'follow_ups' => ['required', 'array', 'max:3'],
            'follow_ups.*.delay_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'follow_ups.*.message' => ['required', 'string', 'max:2000'],
            'daily_cap' => ['required', 'integer', 'min:1', 'max:500'],
            'interval_seconds' => ['required', 'integer', 'min:10', 'max:600'],
            'business_days' => ['required', 'array', 'min:1'],
            'business_days.*' => ['integer', 'between:1,7'],
            'business_start' => ['required', 'date_format:H:i'],
            'business_end' => ['required', 'date_format:H:i'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'use_ai_for_first_message' => ['nullable', 'boolean'],
            'opt_out_keywords' => ['nullable', 'string', 'max:1000'],
            'opt_out_confirmation' => ['nullable', 'string', 'max:500'],
        ]);

        $agent = $this->agents->handle(WhatsAppAgent::TYPE_PROSPECTING);
        $config = ProspectingSettings::normalize([
            'instance_id' => $data['instance_id'] ?? null,
            'first_message' => $data['first_message'],
            'follow_ups' => $data['follow_ups'],
            'daily_cap' => $data['daily_cap'],
            'interval_seconds' => $data['interval_seconds'],
            'business_hours' => [
                'days' => array_map('intval', $data['business_days']),
                'start' => $data['business_start'],
                'end' => $data['business_end'],
                'timezone' => $data['timezone'] ?? 'America/Sao_Paulo',
            ],
            'use_ai_for_first_message' => $request->boolean('use_ai_for_first_message'),
            'opt_out_keywords' => $data['opt_out_keywords'] ?? null,
            'opt_out_confirmation' => $data['opt_out_confirmation'] ?? null,
        ]);

        $agent->fill([
            'name' => $data['name'],
            'provider' => $data['provider'],
            'is_active' => $request->boolean('is_active'),
            'system_prompt' => $data['system_prompt'] ?? null,
            'fallback_message' => $data['fallback_message'] ?? null,
            'cooldown_seconds' => $data['cooldown_seconds'],
            'context_messages' => $data['context_messages'],
            'model' => $data['model'] ?? null,
            'base_url' => $data['base_url'] ?? null,
            'config' => $config,
        ]);

        if (filled($data['api_key'] ?? null)) {
            $agent->api_key = $data['api_key'];
        }

        $agent->save();

        $this->agents->syncUser($agent);

        return redirect()->route('web.whatsapp.agent.prospecting.edit')
            ->with('status', 'Agente de prospecção salvo com sucesso.');
    }
}
