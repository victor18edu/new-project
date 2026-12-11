<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppInstance;
use Illuminate\Support\Facades\DB;

final class StartWhatsAppAttendance
{
    public function handle(
        Contact $contact,
        User $operator,
        ?User $assignedBy = null,
        ?WhatsAppInstance $instance = null,
    ): WhatsAppAttendance {
        $instance ??= $this->resolveInstance($contact, $operator);

        return DB::transaction(function () use ($contact, $operator, $assignedBy, $instance): WhatsAppAttendance {
            // A contact may be attended by different numbers at the same time.
            // Starting an attendance only transfers the previous one for the
            // same number, leaving conversations on other numbers untouched.
            $contact->whatsappAttendances()
                ->open()
                ->when(
                    $instance !== null,
                    fn ($query) => $query->where('whatsapp_instance_id', $instance->id),
                    fn ($query) => $query->whereNull('whatsapp_instance_id'),
                )
                ->each(function (WhatsAppAttendance $attendance): void {
                    $attendance->update([
                        'status' => WhatsAppAttendance::STATUS_TRANSFERRED,
                        'ended_at' => now(),
                    ]);
                });

            $pending = $contact->whatsappAttendances()
                ->pendingHuman()
                ->when(
                    $instance !== null,
                    fn ($query) => $query->where(function ($q) use ($instance): void {
                        $q->where('whatsapp_instance_id', $instance->id)
                            ->orWhereNull('whatsapp_instance_id');
                    }),
                    fn ($query) => $query->whereNull('whatsapp_instance_id'),
                )
                ->latest('id')
                ->lockForUpdate()
                ->first();

            $contact->forceFill(['assigned_user_id' => $operator->id])->save();

            if ($pending) {
                $pending->update([
                    'whatsapp_instance_id' => $pending->whatsapp_instance_id ?: $instance?->id,
                    'operator_id' => $operator->id,
                    'assigned_by_id' => $assignedBy?->id,
                    'status' => WhatsAppAttendance::STATUS_OPEN,
                    'started_at' => now(),
                    'ended_at' => null,
                ]);

                $this->markHandoffNotificationsAsRead($pending);

                return $pending->fresh();
            }

            return $contact->whatsappAttendances()->create([
                'whatsapp_instance_id' => $instance?->id,
                'operator_id' => $operator->id,
                'assigned_by_id' => $assignedBy?->id,
                'status' => WhatsAppAttendance::STATUS_OPEN,
                'started_at' => now(),
            ]);
        });
    }

    private function markHandoffNotificationsAsRead(WhatsAppAttendance $attendance): void
    {
        DB::table('notifications')
            ->whereNull('read_at')
            ->where('type', \App\Notifications\WhatsAppHumanHandoffRequested::class)
            ->where(function ($q) use ($attendance): void {
                $q->where('data->attendance_id', $attendance->id);

                if ($attendance->contact_id && $attendance->whatsapp_instance_id) {
                    $q->orWhere(function ($q2) use ($attendance): void {
                        $q2->where('data->contact_id', $attendance->contact_id)
                            ->where('data->instance_id', $attendance->whatsapp_instance_id);
                    });
                }
            })
            ->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function resolveInstance(Contact $contact, User $operator): ?WhatsAppInstance
    {
        $query = WhatsAppInstance::query()->where('is_active', true)->visibleTo($operator);

        $lastInstanceId = $contact->whatsappMessages()
            ->whereIn('whatsapp_instance_id', (clone $query)->select('id'))
            ->latest('id')
            ->value('whatsapp_instance_id');

        if ($lastInstanceId !== null) {
            $instance = (clone $query)->whereKey($lastInstanceId)->first();

            if ($instance) {
                return $instance;
            }
        }

        $fallbackName = (string) config('services.evolution.instance', 'crm');

        return $query
            ->when($fallbackName !== '', fn ($query) => $query->orderByRaw('name = ? desc', [$fallbackName]))
            ->orderBy('id')
            ->first();
    }
}
