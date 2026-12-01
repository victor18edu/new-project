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
        $instance ??= $this->resolveInstance($contact);

        return DB::transaction(function () use ($contact, $operator, $assignedBy, $instance): WhatsAppAttendance {
            $contact->whatsappAttendances()->open()->each(function (WhatsAppAttendance $attendance): void {
                $attendance->update([
                    'status' => WhatsAppAttendance::STATUS_TRANSFERRED,
                    'ended_at' => now(),
                ]);
            });

            $contact->forceFill(['assigned_user_id' => $operator->id])->save();

            return $contact->whatsappAttendances()->create([
                'whatsapp_instance_id' => $instance?->id,
                'operator_id' => $operator->id,
                'assigned_by_id' => $assignedBy?->id,
                'status' => WhatsAppAttendance::STATUS_OPEN,
                'started_at' => now(),
            ]);
        });
    }

    private function resolveInstance(Contact $contact): ?WhatsAppInstance
    {
        $lastInstanceId = $contact->whatsappMessages()
            ->whereNotNull('whatsapp_instance_id')
            ->latest('id')
            ->value('whatsapp_instance_id');

        if ($lastInstanceId !== null) {
            $instance = WhatsAppInstance::query()
                ->whereKey($lastInstanceId)
                ->where('is_active', true)
                ->first();

            if ($instance) {
                return $instance;
            }
        }

        $fallbackName = (string) config('services.evolution.instance', 'crm');

        return WhatsAppInstance::query()
            ->where('is_active', true)
            ->when($fallbackName !== '', fn ($query) => $query->orderByRaw('name = ? desc', [$fallbackName]))
            ->orderBy('id')
            ->first();
    }
}
