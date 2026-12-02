<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CloseWhatsAppAttendance;
use App\Actions\StartWhatsAppAttendance;
use App\Models\Contact;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppInstance;
use App\Support\OperatorRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WhatsAppAttendanceController extends BaseApiController
{
    public function index(Request $request)
    {
        Gate::authorize('viewHistory', Contact::class);

        $search = trim((string) $request->query('q', ''));
        $operatorId = (string) $request->query('operator_id', '');
        $status = (string) $request->query('status', '');
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $instanceId = (string) $request->query('instance_id', '');

        $query = WhatsAppAttendance::query()
            ->with(['contact:id,name,whatsapp', 'operator:id,name', 'assignedBy:id,name', 'instance:id,name,label'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('contact', function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('whatsapp', 'like', "%{$search}%");
                });
            })
            ->when($operatorId !== '', fn (Builder $query) => $query->where('operator_id', $operatorId))
            ->when($instanceId !== '', fn (Builder $query) => $query->where('whatsapp_instance_id', $instanceId))
            ->when(
                in_array($status, array_keys(WhatsAppAttendance::STATUS_LABELS), true),
                fn (Builder $query) => $query->where('status', $status)
            )
            ->when($from !== '', fn (Builder $query) => $query->whereDate('started_at', '>=', $from))
            ->when($to !== '', fn (Builder $query) => $query->whereDate('started_at', '<=', $to));

        $user = $request->user();
        $visibleIds = WhatsAppInstance::query()
            ->where('is_active', true)
            ->visibleTo($user)
            ->pluck('id');

        if ($instanceId !== '') {
            abort_unless($visibleIds->contains((int) $instanceId), 404);
        }

        if (! OperatorRole::canViewAllConversations($user)) {
            $query->where(function (Builder $query) use ($user, $visibleIds): void {
                $query->where('operator_id', $user->id)
                    ->orWhereIn('whatsapp_instance_id', $visibleIds);
            });
        }

        $attendances = $query->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate(15);

        return $this->paginatedResponse($attendances);
    }

    public function show(WhatsAppAttendance $attendance)
    {
        Gate::authorize('view', $attendance);

        return $this->successResponse(
            message: 'Atendimento encontrado.',
            data: $attendance->load(['contact', 'operator:id,name', 'assignedBy:id,name', 'instance:id,name,label'])
        );
    }

    public function store(
        Request $request,
        Contact $contact,
        StartWhatsAppAttendance $action
    ) {
        Gate::authorize('assign', $contact);

        $instanceId = $request->input('whatsapp_instance_id');
        $instance = filled($instanceId)
            ? WhatsAppInstance::query()
                ->whereKey($instanceId)
                ->where('is_active', true)
                ->visibleTo($request->user())
                ->first()
            : null;

        abort_if(filled($instanceId) && $instance === null, 404);
        abort_if(
            ! OperatorRole::canViewAllConversations($request->user()) && $instance === null,
            403,
            'Nenhum número de WhatsApp está vinculado a você.',
        );

        $attendance = $action->handle($contact, $request->user(), $request->user(), $instance);

        return $this->successResponse(
            message: 'Atendimento assumido com sucesso.',
            data: $attendance->load('instance:id,name,label'),
            status: 201
        );
    }

    public function close(
        Request $request,
        WhatsAppAttendance $attendance,
        CloseWhatsAppAttendance $action
    ) {
        Gate::authorize('close', $attendance);

        $validated = $request->validate([
            'outcome_notes' => 'nullable|string|max:1000',
        ]);

        $attendance = $action->handle($attendance, $validated['outcome_notes'] ?? null);

        return $this->successResponse(
            message: 'Atendimento encerrado com sucesso.',
            data: $attendance
        );
    }
}
