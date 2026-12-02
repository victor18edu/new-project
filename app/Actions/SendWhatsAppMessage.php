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

        $instance ??= $this->resolveInstance($contact, $user);

        if ($instance === null) {
            throw new RuntimeException('Nenhum número de WhatsApp está vinculado a este usuário.');
        }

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

    private function resolveInstance(Contact $contact, ?User $user): ?WhatsAppInstance
    {
        $query = WhatsAppInstance::query()->where('is_active', true);

        if ($user !== null) {
            $query->visibleTo($user);
        }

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
