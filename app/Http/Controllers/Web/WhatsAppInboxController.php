<?php

namespace App\Http\Controllers\Web;

use App\Actions\SendWhatsAppMessage;
use App\Actions\StartWhatsAppAttendance;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\SendWhatsAppMessageRequest;
use App\Models\Contact;
use App\Models\CustomerCategory;
use App\Models\User;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppMessage;
use App\Support\OperatorRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class WhatsAppInboxController extends Controller
{
    public function index(Request $request): View
    {
        return $this->renderInbox($request);
    }

    public function show(Request $request, Contact $contact): View
    {
        Gate::authorize('viewInbox', Contact::class);

        $selected = $this->scopedContacts()->findOrFail($contact->getKey());
        Gate::authorize('viewConversation', $selected);

        return $this->renderInbox($request, $selected);
    }

    public function store(
        SendWhatsAppMessageRequest $request,
        Contact $contact,
        SendWhatsAppMessage $action
    ): RedirectResponse {
        Gate::authorize('sendMessage', $contact);

        $this->scopedContacts()->findOrFail($contact->getKey());
        $instanceId = $request->validated('whatsapp_instance_id');
        $instance = $instanceId ? WhatsAppInstance::query()->whereKey($instanceId)->where('is_active', true)->first() : null;
        $action->handle($contact, $request->validated()['body'], $request->user(), $instance);

        return redirect()->route('web.whatsapp.inbox.contact', $contact)
            ->with('status', 'Mensagem enfileirada para envio.');
    }

    public function assume(Request $request, Contact $contact, StartWhatsAppAttendance $action): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);

        $selected = $this->scopedContacts()->findOrFail($contact->getKey());
        Gate::authorize('assign', $selected);

        $instanceId = $request->input('whatsapp_instance_id', $request->query('instance_id'));
        $instance = filled($instanceId)
            ? WhatsAppInstance::query()->whereKey($instanceId)->where('is_active', true)->first()
            : null;

        $action->handle($selected, $request->user(), $request->user(), $instance);

        return redirect()->route('web.whatsapp.inbox.contact', $selected)
            ->with('status', 'Atendimento assumido com sucesso.');
    }

    public function updates(Request $request, Contact $contact): JsonResponse
    {
        Gate::authorize('viewInbox', Contact::class);

        $selected = $this->scopedContacts()->findOrFail($contact->getKey());
        Gate::authorize('viewConversation', $selected);

        $afterId = max(0, (int) $request->query('after_id', 0));
        $instanceId = (string) $request->query('instance_id', '');
        $since = $this->parseSince($request->query('since'));

        $base = $selected->whatsappMessages()
            ->when($instanceId !== '', fn (Builder $query) => $query->where('whatsapp_instance_id', $instanceId));

        $latestId = (int) (clone $base)->max('id');

        $messages = collect();
        $deletedIds = [];

        if ($afterId > 0) {
            $newMessages = (clone $base)
                ->with(['sender:id,name', 'editor:id,name', 'instance:id,name,label'])
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit(50)
                ->get();

            $changedMessages = collect();
            if ($since !== null) {
                $changedMessages = (clone $base)
                    ->with(['sender:id,name', 'editor:id,name', 'instance:id,name,label'])
                    ->where('id', '<=', $afterId)
                    ->where('updated_at', '>', $since)
                    ->orderBy('id')
                    ->limit(50)
                    ->get();

                $deletedIds = (clone $base)
                    ->withTrashed()
                    ->whereNotNull('deleted_at')
                    ->where('id', '<=', $afterId)
                    ->where('deleted_at', '>', $since)
                    ->pluck('id')
                    ->all();
            }

            $messages = $newMessages->concat($changedMessages)->unique('id')->values();
        }

        $payload = $messages->map(function (WhatsAppMessage $message) use ($selected): array {
            return [
                'id' => $message->id,
                'deleted' => false,
                'html' => view('whatsapp._message', ['message' => $message, 'contact' => $selected])->render(),
            ];
        })->all();

        foreach ($deletedIds as $deletedId) {
            $payload[] = ['id' => (int) $deletedId, 'deleted' => true, 'html' => null];
        }

        return response()->json([
            'messages' => $payload,
            'latest_id' => $latestId,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function sidebar(Request $request): JsonResponse
    {
        Gate::authorize('viewInbox', Contact::class);

        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $categoryId = (string) $request->query('customer_category_id', '');
        $instanceId = (string) $request->query('instance_id', '');
        $selectedId = (int) $request->query('selected_id', 0);

        $contacts = $this->scopedContacts($operatorId, $categoryId, $instanceId)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('contacts.name', 'like', "%{$search}%")
                        ->orWhere('contacts.phone', 'like', "%{$search}%")
                        ->orWhere('contacts.whatsapp', 'like', "%{$search}%")
                        ->orWhere('companies.trade_name', 'like', "%{$search}%");
                });
            })
            ->orderByRaw('COALESCE(latest_message.latest_sent_at, latest_message.latest_created_at) DESC')
            ->orderByDesc('contacts.updated_at')
            ->orderByDesc('contacts.id')
            ->paginate(15)
            ->withQueryString()
            ->setPath(route('web.whatsapp.inbox'));

        $selected = $selectedId > 0 ? Contact::query()->find($selectedId) : null;

        return response()->json([
            'html' => view('whatsapp._sidebar_list', ['contacts' => $contacts, 'selected' => $selected])->render(),
        ]);
    }

    private function parseSince(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function renderInbox(Request $request, ?Contact $selected = null): View
    {
        Gate::authorize('viewInbox', Contact::class);

        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $categoryId = (string) $request->query('customer_category_id', '');
        $instanceId = (string) $request->query('instance_id', '');

        $contacts = $this->scopedContacts($operatorId, $categoryId, $instanceId)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('contacts.name', 'like', "%{$search}%")
                        ->orWhere('contacts.phone', 'like', "%{$search}%")
                        ->orWhere('contacts.whatsapp', 'like', "%{$search}%")
                        ->orWhere('companies.trade_name', 'like', "%{$search}%");
                });
            })
            ->orderByRaw('COALESCE(latest_message.latest_sent_at, latest_message.latest_created_at) DESC')
            ->orderByDesc('contacts.updated_at')
            ->orderByDesc('contacts.id')
            ->paginate(15)
            ->withQueryString();

        $messages = $selected?->whatsappMessages()
            ->with(['sender:id,name', 'editor:id,name', 'instance:id,name,label'])
            ->when($instanceId !== '', fn (Builder $query) => $query->where('whatsapp_instance_id', $instanceId))
            ->latest('created_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        if ($messages !== null) {
            // Paginate newest first, then display oldest first so the latest
            // message sits at the bottom of the conversation.
            $messages->setCollection($messages->getCollection()->reverse()->values());
        }

        $instances = WhatsAppInstance::query()->where('is_active', true)->orderBy('label')->get(['id', 'name', 'label']);
        $defaultInstanceId = $selected?->whatsappMessages()
            ->whereNotNull('whatsapp_instance_id')
            ->latest('id')
            ->value('whatsapp_instance_id');

        return view('whatsapp.inbox', [
            'contacts' => $contacts,
            'selected' => $selected,
            'messages' => $messages,
            'search' => $search,
            'operatorId' => $operatorId,
            'categoryId' => $categoryId,
            'instanceId' => $instanceId,
            'instances' => $instances,
            'defaultInstanceId' => $defaultInstanceId ?: ($instances->first()?->id),
            'operators' => User::query()
                ->whereIn('role', array_keys(OperatorRole::labels()))
                ->orderBy('name')
                ->pluck('name', 'id'),
            'categories' => CustomerCategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'id'),
            'currentAttendance' => $selected?->whatsappAttendances()
                ->with('operator:id,name')
                ->open()
                ->first(),
            'storeRoute' => $selected
                ? route('web.whatsapp.inbox.store', $selected)
                : null,
        ]);
    }

    private function scopedContacts(string $operatorId = '', string $categoryId = '', string $instanceId = ''): Builder
    {
        // SoftDeletes excludes deleted messages automatically. The subquery is
        // deliberately unaliased so the global scope keeps working.
        $latestMessages = WhatsAppMessage::query()
            ->select([
                'whatsapp_messages.contact_id',
                'whatsapp_messages.body as latest_body',
                'whatsapp_messages.direction as latest_direction',
                'whatsapp_messages.status as latest_status',
                'whatsapp_messages.sent_at as latest_sent_at',
                'whatsapp_messages.created_at as latest_created_at',
            ])
            ->whereRaw('whatsapp_messages.id = (select max(wm2.id) from whatsapp_messages as wm2 '
                .'where wm2.contact_id = whatsapp_messages.contact_id and wm2.deleted_at is null)');

        $query = Contact::query()
            ->select('contacts.*')
            ->leftJoin('companies', 'companies.id', '=', 'contacts.company_id')
            ->leftJoinSub($latestMessages, 'latest_message', function ($join): void {
                $join->on('latest_message.contact_id', '=', 'contacts.id');
            })
            ->whereNotNull('contacts.whatsapp')
            ->with(['company:id,trade_name', 'customerCategory:id,name', 'assignedUser:id,name'])
            ->when($operatorId !== '', fn (Builder $query) => $query->where('contacts.assigned_user_id', $operatorId))
            ->when($categoryId !== '', fn (Builder $query) => $query->where('contacts.customer_category_id', $categoryId))
            ->when($instanceId !== '', fn (Builder $query) => $query->whereHas('whatsappMessages', fn (Builder $q) => $q->where('whatsapp_instance_id', $instanceId)));

        $user = auth()->user();

        if (! OperatorRole::canViewAllConversations($user)) {
            $query->where('contacts.assigned_user_id', $user->id);
        }

        return $query;
    }
}
