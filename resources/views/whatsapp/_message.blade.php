@php
    $statusLabels = $statusLabels ?? [
        'queued' => 'Na fila',
        'sent' => 'Enviada',
        'delivered' => 'Entregue',
        'read' => 'Lida',
        'failed' => 'Falhou',
        'received' => 'Recebida',
    ];
@endphp

<div data-message-id="{{ $message->id }}" class="flex {{ $message->direction === 'outbound' ? 'justify-end' : 'justify-start' }}"
     x-data="{
         editing: false,
         body: @js($message->body),
     }">
    <div @class([
        'max-w-[85%] rounded-2xl px-4 py-3 text-sm shadow-sm sm:max-w-[70%]',
        'bg-emerald-50 text-emerald-950' => $message->direction === 'outbound',
        'bg-slate-100 text-slate-800' => $message->direction === 'inbound',
    ])>
        <template x-if="! editing">
            <p class="whitespace-pre-line break-words">{{ $message->body }}</p>
        </template>

        <template x-if="editing">
            <form method="POST" action="{{ route('web.whatsapp.messages.update', [$contact, $message]) }}" class="space-y-2">
                @csrf
                @method('PUT')

                <textarea x-model="body" name="body" rows="3" maxlength="4096" required
                          class="block w-full min-w-[16rem] rounded-lg border-slate-300 text-sm text-slate-900 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>

                @if (filled($message->provider_message_id))
                    <p class="text-xs opacity-70">Ao salvar, a edição também será aplicada no WhatsApp.</p>
                @endif

                <div class="flex justify-end gap-2">
                    <button type="button" @click="editing = false"
                            class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-white/60">
                        Cancelar
                    </button>
                    <button type="submit"
                            class="rounded-lg bg-indigo-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500">
                        Salvar
                    </button>
                </div>
            </form>
        </template>

        <p class="mt-1 text-xs opacity-70">
            {{ ($message->sent_at ?? $message->created_at)?->format('d/m/Y H:i') }}
            · {{ $statusLabels[$message->status] ?? $message->status }}
            @if ($message->instance)
                · {{ $message->instance->label ?: $message->instance->name }}
            @endif
            @if ($message->status === 'failed' && filled(data_get($message->metadata, 'provider_status')))
                · HTTP {{ data_get($message->metadata, 'provider_status') }}
            @endif
            @if ($message->direction === 'outbound' && $message->sender)
                � {{ $message->sender->name }}
                @if (($message->metadata['source'] ?? null) === 'ai_agent')
                    <span class="ml-1 inline-flex items-center rounded-full bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700">Agente</span>
                @endif
                @if (($message->metadata['source'] ?? null) === 'prospecting_agent')
                    <span class="ml-1 inline-flex items-center rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700">Prospecção</span>
                @endif
            @endif
            @if ($message->edited_at)
                · @if (($message->metadata['remote_edit'] ?? null) === 'edited')
                    @if (($message->metadata['remote_edit_source'] ?? null) === 'phone')
                        editado no celular
                    @else
                        editado no WhatsApp
                    @endif
                @else
                    editado localmente
                @endif
                @if ($message->editor)
                    por {{ $message->editor->name }}
                @endif
            @endif
        </p>

        @if (\Illuminate\Support\Facades\Gate::check('update', $message) || \Illuminate\Support\Facades\Gate::check('delete', $message))
            <div class="mt-2 flex flex-wrap items-center gap-2 border-t border-current/10 pt-2 text-xs">
                @can('update', $message)
                    <button type="button" @click="editing = true"
                            class="rounded px-2 py-1 font-medium text-indigo-700 hover:bg-white/60">
                        Editar
                    </button>
                @endcan

                @can('retry', $message)
                    <form method="POST" action="{{ route('web.whatsapp.messages.retry', [$contact, $message]) }}">
                        @csrf
                        <button type="submit"
                                class="rounded px-2 py-1 font-medium text-emerald-700 hover:bg-white/60">
                            Reenviar
                        </button>
                    </form>
                @endcan

                @can('delete', $message)
                    <x-delete-button
                        :action="route('web.whatsapp.messages.destroy', [$contact, $message])"
                        :form-id="'delete-message-'.$contact->id.'-'.$message->id"
                        message="Apagar esta mensagem da conversa e do WhatsApp? Ela continuará registrada no histórico de auditoria."
                        label="Apagar"
                        class="rounded px-2 py-1 font-medium text-red-700 hover:bg-white/60"
                    />
                @endcan
            </div>
        @endif
    </div>
</div>
