<?php

namespace App\Notifications;

use App\Models\WhatsAppAttendance;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class WhatsAppHumanHandoffRequested extends Notification
{
    use Queueable;

    public function __construct(public int $attendanceId) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $attendance = WhatsAppAttendance::query()
            ->with(['contact:id,name,whatsapp', 'instance:id,name,label'])
            ->find($this->attendanceId);

        $contact = $attendance?->contact;
        $contactName = $contact?->name ?: 'Contato';
        $preview = trim((string) data_get($attendance?->metadata, 'preview', ''));
        $summary = trim((string) data_get($attendance?->metadata, 'summary', ''));
        $text = $preview !== '' ? $preview : $summary;

        $url = $contact
            ? route('web.whatsapp.inbox.contact', [
                'contact' => $contact->id,
                'instance_id' => $attendance?->whatsapp_instance_id,
            ])
            : route('web.whatsapp.inbox', ['queue' => 'pending_human']);

        return [
            'type' => 'whatsapp_human_handoff',
            'title' => 'Atendimento humano solicitado',
            'body' => mb_substr($text !== '' ? $text : "O contato {$contactName} está aguardando atendimento humano.", 0, 180),
            'contact_id' => $contact?->id,
            'contact_name' => $contactName,
            'instance_id' => $attendance?->whatsapp_instance_id,
            'attendance_id' => $attendance?->id,
            'url' => $url,
        ];
    }
}
