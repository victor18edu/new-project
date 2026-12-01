@php
    $instances = collect($instances ?? []);
    $defaultInstanceId = $defaultInstanceId ?? $instances->first()?->id;
@endphp

@if (filled($contact->whatsapp))
    <div class="flex min-h-0 flex-1 flex-col gap-4"
         data-conversation
         data-contact-id="{{ $contact->id }}"
         data-updates-url="{{ route('web.whatsapp.inbox.updates', $contact) }}"
         data-instance-id="{{ $instanceId ?? request('instance_id') ?? '' }}"
         data-last-id="{{ $messages->last()?->id ?? 0 }}"
         data-on-first-page="{{ $messages->onFirstPage() ? '1' : '0' }}">
        <div data-chat-scroll class="min-h-0 flex-1 overflow-y-auto pr-1">
            <div class="space-y-4" data-messages-container>
                @forelse ($messages as $message)
                    @include('whatsapp._message', ['message' => $message, 'contact' => $contact])
                @empty
                    <p class="rounded-lg bg-slate-50 px-4 py-6 text-center text-sm text-slate-500" data-empty-placeholder>
                        Nenhuma mensagem trocada com este contato ainda.
                    </p>
                @endforelse
            </div>

            @if ($messages->hasPages())
                <div class="mt-6 border-t border-slate-200 pt-5">
                    {{ $messages->links() }}
                </div>
            @endif
        </div>

        @can('sendMessage', $contact)
            <form method="POST" action="{{ $storeRoute }}" class="shrink-0 border-t border-slate-200 pt-5">
                @csrf

                @if ($instances->isNotEmpty())
                    <div class="mb-3">
                        <label for="whatsapp_instance_id" class="block text-sm font-medium text-slate-700">Enviar por</label>
                        <select id="whatsapp_instance_id" name="whatsapp_instance_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:max-w-xs">
                            @foreach ($instances as $instance)
                                <option value="{{ $instance->id }}" @selected((string) old('whatsapp_instance_id', $defaultInstanceId) === (string) $instance->id)>
                                    {{ $instance->label }}
                                </option>
                            @endforeach
                        </select>
                        @error('whatsapp_instance_id')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                <div>
                    <label for="body" class="block text-sm font-medium text-slate-700">Mensagem</label>
                    <textarea id="body" name="body" rows="4" maxlength="4096" required placeholder="Escreva a mensagem para {{ $contact->name }}" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('body') }}</textarea>
                    @error('body')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                    @error('whatsapp')
                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="mt-4 flex justify-end">
                    <button type="submit" class="inline-flex items-center rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2">
                        Enviar mensagem
                    </button>
                </div>
            </form>
        @else
            <p class="shrink-0 border-t border-slate-200 pt-4 text-sm text-slate-500">
                Você não possui permissão para enviar mensagens nesta conversa.
            </p>
        @endcan

        <div data-new-messages-indicator class="hidden shrink-0 text-center">
            <button type="button" data-scroll-bottom class="rounded-full bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white shadow hover:bg-indigo-500">
                Novas mensagens ↓
            </button>
        </div>

        <script>
            (() => {
                const root = document.querySelector('[data-conversation]');
                const scroller = root?.querySelector('[data-chat-scroll]');
                const container = root?.querySelector('[data-messages-container]');
                const indicator = root?.querySelector('[data-new-messages-indicator]');
                const scrollBtn = root?.querySelector('[data-scroll-bottom]');
                if (!root || !scroller || !container) return;

                let lastId = parseInt(root.dataset.lastId || '0', 10) || 0;
                let since = new Date().toISOString();
                let polling = false;
                let timer = null;

                const nearBottom = () => (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight) < 120;
                const scrollToBottom = () => { scroller.scrollTop = scroller.scrollHeight; indicator?.classList.add('hidden'); };
                scrollToBottom();
                scrollBtn?.addEventListener('click', scrollToBottom);
                scroller.addEventListener('scroll', () => { if (nearBottom()) indicator?.classList.add('hidden'); });

                const upsertMessage = (msg) => {
                    if (!msg?.id) return;
                    const existing = container.querySelector('[data-message-id="' + msg.id + '"]');
                    if (msg.deleted) {
                        if (existing) existing.remove();
                        return;
                    }
                    if (!msg.html) return;
                    if (existing) {
                        // Don't disrupt inline editing.
                        if (existing.__x?.$data?.editing) return;
                        const tpl = document.createElement('template');
                        tpl.innerHTML = msg.html.trim();
                        const fresh = tpl.content.firstElementChild;
                        if (!fresh) return;
                        existing.replaceWith(fresh);
                        if (window.Alpine?.initTree) window.Alpine.initTree(fresh);
                        return;
                    }
                    const empty = container.querySelector('[data-empty-placeholder]');
                    if (empty) empty.remove();
                    const tpl = document.createElement('template');
                    tpl.innerHTML = msg.html.trim();
                    const fresh = tpl.content.firstElementChild;
                    if (!fresh) return;
                    container.appendChild(fresh);
                    if (window.Alpine?.initTree) window.Alpine.initTree(fresh);
                    lastId = Math.max(lastId, parseInt(msg.id, 10) || 0);
                };

                const poll = async () => {
                    if (polling || document.visibilityState !== 'visible') return;
                    // Only poll on first page where new messages appear.
                    if (root.dataset.onFirstPage !== '1') return;
                    polling = true;
                    try {
                        const url = new URL(root.dataset.updatesUrl, window.location.origin);
                        url.searchParams.set('after_id', String(lastId));
                        url.searchParams.set('since', since);
                        const instanceId = root.dataset.instanceId || '';
                        if (instanceId) url.searchParams.set('instance_id', instanceId);
                        const res = await fetch(url.toString(), {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Skip-Loading': '1' },
                            credentials: 'same-origin',
                        });
                        if (res.status === 401 || res.status === 419) { window.location.reload(); return; }
                        if (!res.ok) return;
                        const data = await res.json();
                        if (data.server_time) since = data.server_time;
                        const stick = nearBottom();
                        const messages = Array.isArray(data.messages) ? data.messages : [];
                        let added = 0;
                        for (const msg of messages) {
                            const existed = !!container.querySelector('[data-message-id="' + msg.id + '"]');
                            upsertMessage(msg);
                            if (!existed && !msg.deleted) added++;
                        }
                        if (typeof data.latest_id === 'number') lastId = Math.max(lastId, data.latest_id);
                        if (added > 0) {
                            if (stick) scrollToBottom();
                            else indicator?.classList.remove('hidden');
                        } else if (stick) {
                            // status edits may change height slightly
                            scrollToBottom();
                        }
                    } catch (_) {
                        // ignore transient errors
                    } finally {
                        polling = false;
                    }
                };

                const start = () => { if (!timer) timer = setInterval(poll, 4000); };
                const stop = () => { if (timer) { clearInterval(timer); timer = null; } };

                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState === 'visible') { poll(); start(); }
                    else stop();
                });
                window.addEventListener('focus', () => { if (document.visibilityState === 'visible') poll(); });

                start();
                setTimeout(poll, 1500);
            })();
        </script>
    </div>
@else
    <div class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200" role="status">
        Este contato não possui um número de WhatsApp cadastrado. Edite o contato para adicionar um número antes de enviar mensagens.
    </div>
@endif
