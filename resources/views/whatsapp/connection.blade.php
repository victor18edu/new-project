@extends('layouts.crm')

@section('title', 'Conexão WhatsApp — '.config('app.name', 'Laravel'))

@section('header')
    <h1 class="truncate text-lg font-semibold text-slate-900">Conexões WhatsApp</h1>
    <p class="text-sm text-slate-500">Gerencie múltiplos números conectados ao CRM</p>
@endsection

@section('content')
    <div class="mx-auto max-w-5xl space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('web.whatsapp.inbox') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                </svg>
                Voltar para a inbox
            </a>
            <a href="{{ route('web.whatsapp.agent.edit') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-50 px-3 py-2 text-sm font-semibold text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-100">
                Configurar agente IA
            </a>
        </div>

        <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6">
            <h2 class="text-sm font-semibold text-slate-800">Adicionar número</h2>
            <p class="mt-1 text-sm text-slate-500">Crie uma instância na Evolution para conectar outro WhatsApp.</p>

            <form method="POST" action="{{ route('web.whatsapp.connection.store') }}" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_auto]">
                @csrf
                <div>
                    <label for="label" class="mb-1 block text-xs font-medium text-slate-600">Nome exibido</label>
                    <input id="label" name="label" value="{{ old('label') }}" required maxlength="150"
                           class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                           placeholder="Ex.: Comercial">
                </div>
                <div>
                    <label for="name" class="mb-1 block text-xs font-medium text-slate-600">Identificador (opcional)</label>
                    <input id="name" name="name" value="{{ old('name') }}" maxlength="191"
                           class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                           placeholder="ex.: comercial">
                    <p class="mt-1 text-[11px] text-slate-400">Letras minúsculas, números, hífen ou underscore.</p>
                </div>
                <div>
                    <label for="owner_id" class="mb-1 block text-xs font-medium text-slate-600">Funcionário responsável</label>
                    <select id="owner_id" name="owner_id" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Sem responsável</option>
                        @foreach ($owners as $owner)
                            <option value="{{ $owner->id }}" @selected((string) old('owner_id') === (string) $owner->id)>{{ $owner->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end">
                    <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 sm:w-auto">
                        Adicionar instância
                    </button>
                </div>
            </form>
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            @forelse ($instances as $instance)
                <section x-data="{
                        state: @js($instance['state']),
                        qr: @js($instance['qr']),
                        stale: @js($instance['stale']),
                        refreshing: false,
                        timer: null,
                        async refresh() {
                            if (this.refreshing || document.visibilityState !== 'visible') return;
                            this.refreshing = true;
                            try {
                                const response = await fetch(@js(route('web.whatsapp.connection.qr', ['instance' => $instance['id']])), { headers: { 'X-Skip-Loading': '1', 'Accept': 'application/json' } });
                                if (response.ok) { const data = await response.json(); this.state = data.state; this.qr = data.qr; this.stale = Boolean(data.stale); }
                            } catch (e) {}
                            finally { this.refreshing = false; }
                        },
                        start() { if (!this.timer) this.timer = setInterval(() => this.refresh(), 15000); },
                        stop() { if (this.timer) { clearInterval(this.timer); this.timer = null; } }
                    }"
                    x-init="start(); document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { refresh(); start(); } else { stop(); } })"
                    class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="truncate text-sm font-semibold text-slate-900">{{ $instance['label'] }}</h3>
                            <p class="mt-0.5 text-xs text-slate-500">Instância: <code class="rounded bg-slate-100 px-1 py-0.5">{{ $instance['name'] }}</code></p>
                            <p class="mt-1 text-xs text-slate-500">
                                Responsável:
                                <span class="font-medium text-slate-700">{{ $instance['owner_name'] ?? 'sem responsável' }}</span>
                            </p>
                        </div>
                        <span class="inline-flex shrink-0 items-center gap-2 rounded-full px-3 py-1 text-xs font-medium ring-1"
                              :class="state === 'open' ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : (state === 'close' ? 'bg-slate-100 text-slate-600 ring-slate-200' : 'bg-amber-50 text-amber-700 ring-amber-200')">
                            <span class="size-1.5 rounded-full" :class="state === 'open' ? 'bg-emerald-500' : (state === 'close' ? 'bg-slate-400' : 'bg-amber-500')"></span>
                            <span x-text="state === 'open' ? 'Conectado' : (state === 'not_found' ? 'Não criada' : (state === 'error' ? 'Indisponível' : (state === 'close' ? 'Desconectado' : 'Aguardando')))"></span>
                        </span>
                    </div>

                    <p x-cloak x-show="stale" class="mt-3 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700 ring-1 ring-amber-200" role="status">
                        <svg class="mt-0.5 size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                        </svg>
                        <span>Não foi possível consultar a Evolution agora. Exibindo o último status conhecido.</span>
                    </p>

                    <div class="mt-4 flex min-h-52 flex-col items-center justify-center gap-3 text-center">
                        <template x-if="qr">
                            <div class="space-y-2">
                                <img :src="qr" alt="QR Code para parear o WhatsApp" class="mx-auto size-52 rounded-xl bg-white p-2 ring-1 ring-slate-200">
                                <p class="text-xs text-slate-500">WhatsApp → Dispositivos conectados → escanear.</p>
                            </div>
                        </template>

                        <template x-if="!qr && state === 'open'">
                            <div class="space-y-2">
                                <span class="mx-auto flex size-11 items-center justify-center rounded-full bg-emerald-50 text-emerald-600">
                                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" /></svg>
                                </span>
                                <p class="text-sm font-medium text-slate-800">WhatsApp conectado</p>
                            </div>
                        </template>

                        <template x-if="!qr && state === 'close'">
                            <div class="space-y-2">
                                <span class="mx-auto flex size-11 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 11.25a8.25 8.25 0 01-11.7 7.5L3.75 20.25l1.5-4.8a8.25 8.25 0 1115-4.2z" /></svg>
                                </span>
                                <p class="text-sm font-medium text-slate-800">WhatsApp desconectado</p>
                                <p class="text-xs text-slate-500">Use "Reconectar / gerar QR" para conectar este número novamente.</p>
                            </div>
                        </template>

                        <template x-if="!qr && state === 'error'">
                            <div class="space-y-2">
                                <span class="mx-auto flex size-11 items-center justify-center rounded-full bg-amber-50 text-amber-500">
                                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.5h.008v.008H12v-.008zM10.34 3.94l-8.4 14.55A1.5 1.5 0 003.24 21h17.52a1.5 1.5 0 001.3-2.51l-8.4-14.55a1.5 1.5 0 00-2.6 0z" /></svg>
                                </span>
                                <p class="text-sm font-medium text-slate-800">Não foi possível consultar a Evolution</p>
                                <p class="text-xs text-slate-500">Tente novamente em instantes.</p>
                            </div>
                        </template>

                        <template x-if="!qr && state !== 'open' && state !== 'close' && state !== 'error'">
                            <div class="space-y-2">
                                <span class="mx-auto flex size-11 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 11.25a8.25 8.25 0 01-11.7 7.5L3.75 20.25l1.5-4.8a8.25 8.25 0 1115-4.2z" /></svg>
                                </span>
                                <p class="text-sm font-medium text-slate-800">QR Code indisponível</p>
                                <p class="text-xs text-slate-500">Configure a instância para gerar um novo QR.</p>
                            </div>
                        </template>
                    </div>

                    <form method="POST" action="{{ route('web.whatsapp.connection.owner', ['instance' => $instance['id']]) }}" class="mt-4 flex flex-wrap items-end gap-2 border-t border-slate-100 pt-4">
                        @csrf
                        <div class="min-w-0 flex-1">
                            <label for="owner-{{ $instance['id'] }}" class="mb-1 block text-xs font-medium text-slate-600">Funcionário responsável</label>
                            <select id="owner-{{ $instance['id'] }}" name="owner_id" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">Sem responsável</option>
                                @foreach ($owners as $owner)
                                    <option value="{{ $owner->id }}" @selected((string) $instance['owner_id'] === (string) $owner->id)>{{ $owner->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button type="submit" class="rounded-lg bg-slate-800 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-700">
                            Salvar responsável
                        </button>
                    </form>

                    <form method="POST" action="{{ route('web.whatsapp.connection.configure', ['instance' => $instance['id']]) }}" class="mt-4">
                        @csrf
                        <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2">
                            <span x-text="state === 'close' ? 'Reconectar / gerar QR' : (state === 'open' ? 'Reconfigurar conexão' : 'Gerar QR Code')"></span>
                        </button>
                    </form>

                    <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
                        <form id="disconnect-instance-{{ $instance['id'] }}" method="POST" action="{{ route('web.whatsapp.connection.disconnect', ['instance' => $instance['id']]) }}" class="hidden">
                            @csrf
                        </form>
                        <button
                            type="button"
                            x-show="state === 'open' || state === 'connecting' || state === 'error'"
                            class="inline-flex items-center justify-center rounded-lg bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700 ring-1 ring-amber-200 transition hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2"
                            data-confirm-message="Desconectar o WhatsApp de {{ $instance['label'] }}? O número poderá ser reconectado depois por QR Code."
                            data-confirm-form-id="disconnect-instance-{{ $instance['id'] }}"
                            @click='$dispatch("crm-confirm", { message: $el.dataset.confirmMessage, formId: $el.dataset.confirmFormId, title: "Confirmar desconexão", confirmLabel: "Desconectar" })'
                        >
                            Desconectar
                        </button>

                        <x-delete-button
                            :action="route('web.whatsapp.connection.destroy', ['instance' => $instance['id']])"
                            :form-id="'delete-instance-'.$instance['id']"
                            :message="'Excluir a instância '.$instance['label'].'? A conexão será removida da Evolution e o cadastro local será apagado. O histórico de mensagens é preservado, mas ficará sem vínculo com esta instância.'"
                            label="Excluir instância"
                            class="inline-flex items-center justify-center rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700 ring-1 ring-rose-200 transition hover:bg-rose-100 focus:outline-none focus:ring-2 focus:ring-rose-500 focus:ring-offset-2"
                        />
                    </div>
                </section>
            @empty
                <section class="rounded-2xl bg-white p-6 text-sm text-slate-500 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 lg:col-span-2">
                    Nenhuma instância cadastrada. Adicione um número acima para começar.
                </section>
            @endforelse
        </div>

        <section class="rounded-2xl bg-slate-100/70 p-5 ring-1 ring-slate-200/80">
            <h2 class="text-sm font-semibold text-slate-800">Aviso operacional</h2>
            <p class="mt-2 text-sm leading-relaxed text-slate-600">
                Cada instância representa um número conectado por QR Code (WhatsApp Web/Baileys, não oficial). Use números dedicados, evite disparos em massa e monitore a RAM da VM GCP <code class="rounded bg-white px-1 py-0.5 text-xs ring-1 ring-slate-200">e2-micro</code> antes de conectar vários números.
            </p>
        </section>
    </div>
@endsection
