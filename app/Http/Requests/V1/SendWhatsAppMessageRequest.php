<?php

namespace App\Http\Requests\V1;

use App\Models\Contact;
use App\Models\WhatsAppInstance;
use App\Support\WhatsAppPhone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class SendWhatsAppMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $contact = $this->route('contact');

        return $contact instanceof Contact && $this->user()?->can('update', $contact) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:4096'],
            'whatsapp_instance_id' => ['nullable', 'integer', 'exists:whatsapp_instances,id,is_active,1'],
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $contact = $this->route('contact');

                if (! $contact instanceof Contact || WhatsAppPhone::normalize($contact->whatsapp) !== null) {
                    $this->validateInstanceAccess($validator);

                    return;
                }

                $validator->errors()->add('whatsapp', 'O contato não possui um número de WhatsApp válido.');
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required' => 'A mensagem é obrigatória.',
            'body.string' => 'A mensagem deve ser um texto.',
            'body.max' => 'A mensagem não pode exceder 4096 caracteres.',
        ];
    }

    private function validateInstanceAccess(Validator $validator): void
    {
        $instanceId = $this->input('whatsapp_instance_id');
        $user = $this->user();

        if ($user === null) {
            return;
        }

        $available = WhatsAppInstance::query()
            ->where('is_active', true)
            ->visibleTo($user);

        if (blank($instanceId)) {
            if (! (clone $available)->exists()) {
                $validator->errors()->add(
                    'whatsapp_instance_id',
                    'Nenhum número de WhatsApp está vinculado a você.',
                );
            }

            return;
        }

        if (! (clone $available)->whereKey($instanceId)->exists()) {
            $validator->errors()->add(
                'whatsapp_instance_id',
                'Você não pode enviar mensagens por um número de outro funcionário.',
            );
        }
    }
}
