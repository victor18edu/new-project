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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class WhatsAppInboxController extends Controller
{
    /** @var Collection<int, int>|null */
    private ?Collection $cachedVisibleInstanceIds = null;

    public function index(Request $request): View
    {
        return $this->renderInbox($request);
    }

    public function show(Request $request, Contact $contact): View
    {
        Gate::authorize('viewInbox', Contact::class);
        Gate::authorize('viewConversation', $contact);

        return $this->renderInbox($request, $contact);
    }

    public function store(
        SendWhatsAppMessageRequest $request,
        Contact $contact,
        SendWhatsAppMessage $action
    ): RedirectResponse {
        Gate::authorize('sendMessage', $contact);

        $instance = $this->resolveInstance($request, $contact, $request->user());

        abort_if($instance === null, 403, 'Nenhum número de WhatsApp está vinculado a você.');

        $action->handle($contact, $request->validated()['body'], $request->user(), $instance);

        return redirect()->route('web.whatsapp.inbox.contact', [
            'contact' => $contact,
            'instance_id' => $instance?->id,
        ])->with('status', 'Mensagem enfileirada para envio.');
    }

    public function assume(Request $request, Contact $contact, StartWhatsAppAttendance $action): RedirectResponse
    {
        Gate::authorize('viewInbox', Contact::class);
        Gate::authorize('assign', $contact);

        $instance = $this->resolveInstance($request, $contact, $request->user());

        abort_if($instance === null, 403, 'Nenhum número de WhatsApp está vinculado a você.');

        $action->handle($contact, $request->user(), $request->user(), $instance);

        return redirect()->route('web.whatsapp.inbox.contact', [
            'contact' => $contact,
            'instance_id' => $instance?->id,
        ])->with('status', 'Atendimento assumido com sucesso.');
    }

    public function updates(Request $request, Contact $contact): JsonResponse
    {
        Gate::authorize('viewInbox', Contact::class);
        Gate::authorize('viewConversation', $contact);

        $afterId = max(0, (int) $request->query('after_id', 0));
        $since = $this->parseSince($request->query('since'));
        $visibleIds = $this->visibleInstanceIds($request->user());

        $requestedInstanceId = $request->query('instance_id');
        if (filled($requestedInstanceId)) {
            abort_unless($visibleIds->contains((int) $requestedInstanceId), 404);
        }

        $base = $contact->whatsappMessages()
            ->when(
                filled($requestedInstanceId),
                fn (Builder $query) => $query->where('whatsapp_instance_id', (int) $requestedInstanceId),
                fn (Builder $query) => $query->whereIn('whatsapp_instance_id', $visibleIds),
            );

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

        $payload = $messages->map(function (WhatsAppMessage $message) use ($contact): array {
            return [
                'id' => $message->id,
                'deleted' => false,
                'html' => view('whatsapp._message', ['message' => $message, 'contact' => $contact])->render(),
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

        $user = $request->user();
        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $categoryId = (string) $request->query('customer_category_id', '');
        $instanceId = (string) $request->query('instance_id', '');
        $queue = (string) $request->query('queue', '');
        $selectedId = (int) $request->query('selected_id', 0);
        $selectedInstanceId = (int) $request->query('selected_instance_id', 0);

        $contacts = $this->conversationQuery($user)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('contacts.name', 'like', "%{$search}%")
                        ->orWhere('contacts.phone', 'like', "%{$search}%")
                        ->orWhere('contacts.whatsapp', 'like', "%{$search}%")
                        ->orWhere('companies.trade_name', 'like', "%{$search}%");
                });
            })
            ->when($operatorId !== '', fn (Builder $query) => $query->where('contacts.assigned_user_id', $operatorId))
            ->when($categoryId !== '', fn (Builder $query) => $query->where('contacts.customer_category_id', $categoryId))
            ->when($instanceId !== '', fn (Builder $query) => $query->where('conversations.whatsapp_instance_id', $instanceId))
            ->when($queue === 'pending_human', function (Builder $query): void {
                $query->whereExists(function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('whatsapp_attendances')
                        ->whereColumn('whatsapp_attendances.contact_id', 'conversations.contact_id')
                        ->whereColumn('whatsapp_attendances.whatsapp_instance_id', 'conversations.whatsapp_instance_id')
                        ->where('whatsapp_attendances.status', \App\Models\WhatsAppAttendance::STATUS_PENDING_HUMAN);
                });
            })
            ->orderByRaw('COALESCE(latest_message.sent_at, latest_message.created_at) DESC')
            ->orderByDesc('latest_message.id')
            ->orderByDesc('contacts.id')
            ->paginate(15)
            ->withQueryString()
            ->setPath(route('web.whatsapp.inbox', array_filter(['queue' => $queue ?: null])));

        $selected = $selectedId > 0 ? Contact::query()->find($selectedId) : null;

        return response()->json([
            'html' => view('whatsapp._sidebar_list', [
                'contacts' => $contacts,
                'selected' => $selected,
                'selectedInstanceId' => $selectedInstanceId ?: null,
            ])->render(),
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

        $user = $request->user();
        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $categoryId = (string) $request->query('customer_category_id', '');
        $instanceId = (string) $request->query('instance_id', '');
        $queue = (string) $request->query('queue', '');

        $contacts = $this->conversationQuery($user)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('contacts.name', 'like', "%{$search}%")
                        ->orWhere('contacts.phone', 'like', "%{$search}%")
                        ->orWhere('contacts.whatsapp', 'like', "%{$search}%")
                        ->orWhere('companies.trade_name', 'like', "%{$search}%");
                });
            })
            ->when($operatorId !== '', fn (Builder $query) => $query->where('contacts.assigned_user_id', $operatorId))
            ->when($categoryId !== '', fn (Builder $query) => $query->where('contacts.customer_category_id', $categoryId))
            ->when($instanceId !== '', fn (Builder $query) => $query->where('conversations.whatsapp_instance_id', $instanceId))
            ->when($queue === 'pending_human', function (Builder $query): void {
                $query->whereExists(function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('whatsapp_attendances')
                        ->whereColumn('whatsapp_attendances.contact_id', 'conversations.contact_id')
                        ->whereColumn('whatsapp_attendances.whatsapp_instance_id', 'conversations.whatsapp_instance_id')
                        ->where('whatsapp_attendances.status', \App\Models\WhatsAppAttendance::STATUS_PENDING_HUMAN);
                });
            })
            ->orderByRaw('COALESCE(latest_message.sent_at, latest_message.created_at) DESC')
            ->orderByDesc('latest_message.id')
            ->orderByDesc('contacts.id')
            ->paginate(15)
            ->withQueryString();

        $selectedInstanceId = $selected !== null
            ? $this->resolveInstanceId($request, $selected, $user)
            : null;

        // The contact only exists for this user through the numbers they own.
        // If every conversation of the contact belongs to another operator we
        // deny access instead of showing an empty thread.
        abort_if($selected !== null && $selectedInstanceId === null, 404);

        $messages = $selected !== null && $selectedInstanceId !== null
            ? $selected->whatsappMessages()
                ->with(['sender:id,name', 'editor:id,name', 'instance:id,name,label'])
                ->where('whatsapp_instance_id', $selectedInstanceId)
                ->latest('created_at')
                ->latest('id')
                ->paginate(20)
                ->withQueryString()
            : null;

        if ($messages !== null) {
            // Paginate newest first, then display oldest first so the latest
            // message sits at the bottom of the conversation.
            $messages->setCollection($messages->getCollection()->reverse()->values());
        }

        $instances = $this->visibleInstanceQuery($user)
            ->orderBy('label')
            ->get(['id', 'name', 'label', 'owner_id']);

        $currentAttendance = $selected !== null && $selectedInstanceId !== null
            ? $selected->whatsappAttendances()
                ->with('operator:id,name')
                ->blockingAgent()
                ->where('whatsapp_instance_id', $selectedInstanceId)
                ->latest('id')
                ->first()
            : null;

        return view('whatsapp.inbox', [
            'contacts' => $contacts,
            'selected' => $selected,
            'selectedInstanceId' => $selectedInstanceId,
            'messages' => $messages,
            'search' => $search,
            'operatorId' => $operatorId,
            'categoryId' => $categoryId,
            'instanceId' => $instanceId,
            'queue' => $queue,
            'instances' => $instances,
            'defaultInstanceId' => $selectedInstanceId ?: ($instances->first()?->id),
            'operators' => User::query()
                ->whereIn('role', array_keys(OperatorRole::labels()))
                ->orderBy('name')
                ->pluck('name', 'id'),
            'categories' => CustomerCategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'id'),
            'currentAttendance' => $currentAttendance,
            'storeRoute' => $selected
                ? route('web.whatsapp.inbox.store', ['contact' => $selected, 'instance_id' => $selectedInstanceId])
                : null,
        ]);
    }

    /**
     * One row per (contact, instance) pair, which is the unit of a conversation
     * in the hybrid model. Managers see every pair; operators only the pairs
     * that belong to the numbers they own.
     */
    private function conversationQuery(User $user): Builder
    {
        $latest = WhatsAppMessage::query()
            ->select('contact_id', 'whatsapp_instance_id')
            ->selectRaw('MAX(id) as latest_message_id')
            ->whereNotNull('whatsapp_instance_id')
            ->groupBy('contact_id', 'whatsapp_instance_id');

        return Contact::query()
            ->fromSub($latest, 'conversations')
            ->join('contacts', 'contacts.id', '=', 'conversations.contact_id')
            ->leftJoin('companies', 'companies.id', '=', 'contacts.company_id')
            ->join('whatsapp_messages as latest_message', 'latest_message.id', '=', 'conversations.latest_message_id')
            ->leftJoin('whatsapp_instances as conversation_instance', 'conversation_instance.id', '=', 'conversations.whatsapp_instance_id')
            ->select([
                'contacts.*',
                'conversations.whatsapp_instance_id as conversation_instance_id',
                'latest_message.body as latest_body',
                'latest_message.direction as latest_direction',
                'latest_message.status as latest_status',
                'latest_message.sent_at as latest_sent_at',
                'latest_message.created_at as latest_created_at',
                'conversation_instance.label as conversation_instance_label',
            ])
            ->with(['company:id,trade_name', 'customerCategory:id,name', 'assignedUser:id,name'])
            ->when(
                ! OperatorRole::canViewAllConversations($user),
                fn (Builder $query) => $query->whereIn('conversations.whatsapp_instance_id', $this->visibleInstanceIds($user)),
            );
    }

    private function resolveInstance(Request $request, Contact $contact, User $user): ?WhatsAppInstance
    {
        $instanceId = $this->resolveInstanceId($request, $contact, $user);

        if ($instanceId === null) {
            return null;
        }

        return $this->visibleInstanceQuery($user)->whereKey($instanceId)->first();
    }

    private function resolveInstanceId(Request $request, Contact $contact, User $user): ?int
    {
        $visibleIds = $this->visibleInstanceIds($user);
        $requested = $request->query('instance_id', $request->input('whatsapp_instance_id'));

        if (filled($requested)) {
            $instanceId = (int) $requested;
            abort_unless($visibleIds->contains($instanceId), 404);

            return $instanceId;
        }

        $latest = $contact->whatsappMessages()
            ->whereIn('whatsapp_instance_id', $visibleIds)
            ->latest('id')
            ->value('whatsapp_instance_id');

        if ($latest !== null) {
            return (int) $latest;
        }

        // A contact without any conversation is a valid starting point: use
        // the first number the user owns. A contact that only talks through
        // numbers owned by others must not be reachable.
        $hasConversations = $contact->whatsappMessages()->exists();

        return $hasConversations ? null : $visibleIds->first();
    }

    private function visibleInstanceQuery(User $user): Builder
    {
        return WhatsAppInstance::query()
            ->where('is_active', true)
            ->visibleTo($user);
    }

    /** @return Collection<int, int> */
    private function visibleInstanceIds(User $user): Collection
    {
        return $this->cachedVisibleInstanceIds ??= $this->visibleInstanceQuery($user)->pluck('id');
    }
}
