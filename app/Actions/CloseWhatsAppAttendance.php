<?php

namespace App\Actions;

use App\Jobs\SendProspectingMessageJob;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppProspect;
use App\Notifications\WhatsAppHumanHandoffRequested;
use Illuminate\Support\Facades\DB;

final class CloseWhatsAppAttendance
{
    public function handle(WhatsAppAttendance $attendance, ?string $outcomeNotes = null): WhatsAppAttendance
    {
        $attendance->update([
            'status' => WhatsAppAttendance::STATUS_CLOSED,
            'ended_at' => now(),
            'outcome_notes' => $outcomeNotes,
        ]);

        $this->markHandoffNotificationsAsRead($attendance);
        $this->resumePausedProspects($attendance);

        return $attendance;
    }

    private function markHandoffNotificationsAsRead(WhatsAppAttendance $attendance): void
    {
        DB::table('notifications')
            ->whereNull('read_at')
            ->where('type', WhatsAppHumanHandoffRequested::class)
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

    private function resumePausedProspects(WhatsAppAttendance $attendance): void
    {
        if (! $attendance->contact_id || ! $attendance->whatsapp_instance_id) {
            return;
        }

        $stillBlocked = WhatsAppAttendance::query()
            ->where('contact_id', $attendance->contact_id)
            ->where('whatsapp_instance_id', $attendance->whatsapp_instance_id)
            ->blockingAgent()
            ->exists();

        if ($stillBlocked) {
            return;
        }

        $prospects = WhatsAppProspect::query()
            ->where('contact_id', $attendance->contact_id)
            ->where('whatsapp_instance_id', $attendance->whatsapp_instance_id)
            ->where('status', WhatsAppProspect::STATUS_PAUSED)
            ->where('error', 'Aguardando atendimento humano.')
            ->get();

        foreach ($prospects as $prospect) {
            if ($prospect->opted_out_at !== null || $prospect->last_inbound_at !== null) {
                continue;
            }

            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_ACTIVE,
                'next_send_at' => now(),
                'error' => null,
            ])->save();

            SendProspectingMessageJob::dispatch($prospect->id, $prospect->step)->delay(now());
        }
    }
}
