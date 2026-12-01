<?php

namespace App\Actions;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppMessage;
use App\Support\WhatsAppPhone;
use RuntimeException;

final class SendWhatsAppMessage
{
    public function handle(
        Contact $contact,
        string $body,
        ?User $user = null,
        ?WhatsAppInstance $instance = null,
    ): WhatsAppMessage {
        if (WhatsAppPhone::normalize($contact->whatsapp) === null) {
            throw new RuntimeException('O contato não possui um número de WhatsApp válido.');
        }

        $instance ??= $this->resolveInstance($contact);

        $message = $contact->whatsappMessages()->create([
            'whatsapp_instance_id' => $instance?->id,
            'user_id' => $user?->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status' => WhatsAppMessage::STATUS_QUEUED,
            'body' => $body,
        ]);

        SendWhatsAppMessageJob::dispatch((int) $message->getKey());

        return $message;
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
