<?php

namespace App\Http\Controllers\Web;

use App\Actions\EnsureWhatsAppAgent;
use App\Http\Controllers\Controller;
use App\Jobs\SendProspectingMessageJob;
use App\Models\Contact;
use App\Models\CustomerCategory;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppProspect;
use App\Support\OperatorRole;
use App\Support\ProspectingSettings;
use App\Support\WhatsAppPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class WhatsAppProspectingController extends Controller
{
    public function index(Request $request, EnsureWhatsAppAgent $agents): View
    {
        Gate::authorize('viewInbox', Contact::class);

        $user = $request->user();
        $agent = $agents->handle(WhatsAppAgent::TYPE_PROSPECTING);
        $settings = ProspectingSettings::fromAgent($agent);

        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $categoryId = (string) $request->query('customer_category_id', '');

        $contacts = Contact::query()
            ->with(['company:id,trade_name,city', 'assignedUser:id,name', 'customerCategory:id,name'])
            ->whereNotNull('whatsapp')
            ->where('whatsapp', '!=', '')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('whatsapp', 'like', "%{$search}%")
                        ->orWhereHas('company', fn ($query) => $query->where('trade_name', 'like', "%{$search}%"));
                });
            })
            ->when($operatorId !== '', fn ($query) => $query->where('assigned_user_id', $operatorId))
            ->when($categoryId !== '', fn ($query) => $query->where('customer_category_id', $categoryId))
            ->whereNotIn('id', WhatsAppProspect::query()->select('contact_id')->whereIn('status', [
                WhatsAppProspect::STATUS_QUEUED,
                WhatsAppProspect::STATUS_ACTIVE,
                WhatsAppProspect::STATUS_PAUSED,
                WhatsAppProspect::STATUS_OPTED_OUT,
                WhatsAppProspect::STATUS_REPLIED,
                WhatsAppProspect::STATUS_HANDED_OFF,
            ]))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $instances = WhatsAppInstance::query()
            ->where('is_active', true)
            ->visibleTo($user)
            ->orderBy('label')
            ->orderBy('id')
            ->get(['id', 'name', 'label', 'status', 'disconnected_at', 'is_active']);

        $defaultInstanceId = $settings->instanceId();
        $defaultInstance = $instances->firstWhere('id', $defaultInstanceId);

        if ($defaultInstance === null || ! $defaultInstance->isReadyToSend()) {
            $defaultInstance = $instances->first(fn (WhatsAppInstance $instance): bool => $instance->isReadyToSend());
        }

        $defaultInstanceId = $defaultInstance?->id ?? $instances->first()?->id;
        $hasConnectedInstance = $instances->contains(fn (WhatsAppInstance $instance): bool => $instance->isReadyToSend());

        $prospects = WhatsAppProspect::query()
            ->with(['contact:id,name,whatsapp', 'instance:id,name,label', 'agent:id,name'])
            ->latest('id')
            ->limit(50)
            ->get();

        $counts = [
            'pending' => WhatsAppProspect::query()->whereIn('status', [WhatsAppProspect::STATUS_QUEUED, WhatsAppProspect::STATUS_ACTIVE])->count(),
            'replied' => WhatsAppProspect::query()->whereIn('status', [WhatsAppProspect::STATUS_REPLIED, WhatsAppProspect::STATUS_HANDED_OFF])->count(),
            'opted_out' => WhatsAppProspect::query()->where('status', WhatsAppProspect::STATUS_OPTED_OUT)->count(),
            'exhausted' => WhatsAppProspect::query()->where('status', WhatsAppProspect::STATUS_EXHAUSTED)->count(),
        ];

        return view('whatsapp.prospecting', [
            'agent' => $agent,
            'settings' => $settings,
            'contacts' => $contacts,
            'prospects' => $prospects,
            'counts' => $counts,
            'instances' => $instances,
            'defaultInstanceId' => $defaultInstanceId,
            'hasConnectedInstance' => $hasConnectedInstance,
            'search' => $search,
            'operatorId' => $operatorId,
            'categoryId' => $categoryId,
            'operators' => User::query()
                ->whereIn('role', array_keys(OperatorRole::labels()))
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'id'),
            'categories' => CustomerCategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'id'),
        ]);
    }

    public function store(Request $request, EnsureWhatsAppAgent $agents): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);

        $data = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1', 'max:200'],
            'contact_ids.*' => ['integer', 'exists:contacts,id'],
            'instance_id' => ['required', 'integer', 'exists:whatsapp_instances,id'],
            'use_ai' => ['nullable', 'boolean'],
        ]);

        $agent = $agents->handle(WhatsAppAgent::TYPE_PROSPECTING);

        if (! $agent->is_active) {
            return back()->with('error', 'Ative o agente de prospecção antes de iniciar.');
        }

        $instance = WhatsAppInstance::query()
            ->where('is_active', true)
            ->visibleTo($request->user())
            ->find($data['instance_id']);

        if ($instance === null) {
            return back()->with('error', 'Número de WhatsApp indisponível para o seu usuário.');
        }

        if (! $instance->isReadyToSend()) {
            return back()->with('error', 'O número selecionado não está conectado ao WhatsApp. Conecte-o em "Conexões WhatsApp" antes de iniciar a prospecção.');
        }

        $settings = ProspectingSettings::fromAgent($agent);
        $contacts = Contact::query()->whereIn('id', $data['contact_ids'])->get();
        $batchId = (string) Str::uuid();
        $started = 0;
        $skipped = 0;

        foreach ($contacts->values() as $index => $contact) {
            if (WhatsAppPhone::normalize($contact->whatsapp) === null) {
                $skipped++;

                continue;
            }

            $prospect = WhatsAppProspect::query()
                ->where('contact_id', $contact->id)
                ->where('whatsapp_instance_id', $instance->id)
                ->first();

            if ($prospect && in_array($prospect->status, [
                WhatsAppProspect::STATUS_OPTED_OUT,
                WhatsAppProspect::STATUS_REPLIED,
                WhatsAppProspect::STATUS_HANDED_OFF,
                WhatsAppProspect::STATUS_ACTIVE,
                WhatsAppProspect::STATUS_QUEUED,
            ], true)) {
                $skipped++;

                continue;
            }

            $prospect ??= new WhatsAppProspect([
                'contact_id' => $contact->id,
                'whatsapp_instance_id' => $instance->id,
            ]);

            $prospect->fill([
                'agent_id' => $agent->id,
                'batch_id' => $batchId,
                'status' => WhatsAppProspect::STATUS_QUEUED,
                'step' => 0,
                'attempts' => 0,
                'next_send_at' => now(),
                'last_sent_at' => null,
                'last_inbound_at' => null,
                'opted_out_at' => null,
                'error' => null,
                'metadata' => array_merge($prospect->metadata ?? [], [
                    'use_ai' => $request->boolean('use_ai'),
                    'started_by' => $request->user()?->id,
                ]),
            ])->save();

            SendProspectingMessageJob::dispatch($prospect->id, 0)
                ->delay(now()->addSeconds($index * max(1, $settings->intervalSeconds())));

            $started++;
        }

        $message = "Prospecção iniciada para {$started} contato(s).";

        if ($skipped > 0) {
            $message .= " {$skipped} contato(s) ignorado(s) por número inválido ou opt-out.";
        }

        return back()->with('status', $message);
    }

    public function pause(Request $request, WhatsAppProspect $prospect): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);
        $this->authorizeProspect($request, $prospect);

        if ($prospect->isPending()) {
            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_PAUSED,
                'next_send_at' => null,
            ])->save();
        }

        return back()->with('status', 'Prospecção pausada.');
    }

    public function resume(Request $request, WhatsAppProspect $prospect): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);
        $this->authorizeProspect($request, $prospect);

        if ($prospect->status === WhatsAppProspect::STATUS_PAUSED) {
            if ($prospect->last_inbound_at !== null || in_array($prospect->status, [WhatsAppProspect::STATUS_HANDED_OFF, WhatsAppProspect::STATUS_REPLIED, WhatsAppProspect::STATUS_OPTED_OUT], true)) {
                return back()->with('error', 'Este contato já respondeu ou foi encaminhado e não pode voltar para a cadência.');
            }

            $prospect->loadMissing('instance');

            if (! $prospect->instance?->isReadyToSend()) {
                return back()->with('error', 'Não é possível retomar: o número de WhatsApp está desconectado ou inativo.');
            }

            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_ACTIVE,
                'next_send_at' => now(),
                'error' => null,
            ])->save();

            SendProspectingMessageJob::dispatch($prospect->id, $prospect->step);
        }

        return back()->with('status', 'Prospecção retomada.');
    }

    public function destroy(Request $request, WhatsAppProspect $prospect): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);
        $this->authorizeProspect($request, $prospect);

        $prospect->delete();

        return back()->with('status', 'Contato removido da prospecção. O histórico de mensagens foi mantido.');
    }

    private function authorizeProspect(Request $request, WhatsAppProspect $prospect): void
    {
        $prospect->loadMissing('instance');

        abort_if($prospect->instance === null || ! $prospect->instance->isVisibleTo($request->user()), 404);
    }
}
