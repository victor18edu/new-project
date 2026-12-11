@extends('layouts.crm')

@section('title', 'WhatsApp — '.config('app.name', 'Laravel'))

@section('header')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="truncate text-lg font-semibold text-slate-900">WhatsApp</h1>
            <p class="text-sm text-slate-500">Conversas por número de WhatsApp</p>
        </div>

        <a href="{{ route('web.whatsapp.history') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-indigo-600 shadow-sm ring-1 ring-slate-200 hover:bg-indigo-50">
            Histórico de atendimentos
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H18v4.5M18 6l-7.5 7.5M18 13.5V18a1.5 1.5 0 01-1.5 1.5H6A1.5 1.5 0 014.5 18V7.5A1.5 1.5 0 016 6h4.5" />
            </svg>
        </a>
    </div>
@endsection

@section('content')
    <div class="grid gap-5 lg:grid-cols-[20rem_minmax(0,1fr)]">
        <section class="overflow-hidden rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
            <form method="GET" action="{{ route('web.whatsapp.inbox') }}" class="space-y-3 border-b border-slate-200 p-4">
                <div>
                    <label for="inbox-search" class="sr-only">Buscar conversa</label>
                    <input id="inbox-search" type="search" name="q" value="{{ $search }}" placeholder="Buscar contato ou empresa" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label for="inbox-operator" class="block text-xs font-medium text-slate-600">Operador</label>
                        <select id="inbox-operator" name="operator_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Todos</option>
                            @foreach ($operators as $id => $name)
                                <option value="{{ $id }}" @selected((string) $id === $operatorId)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="inbox-category" class="block text-xs font-medium text-slate-600">Categoria</label>
                        <select id="inbox-category" name="customer_category_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Todas</option>
                            @foreach ($categories as $id => $name)
                                <option value="{{ $id }}" @selected((string) $id === $categoryId)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div>
                    <label for="inbox-instance" class="block text-xs font-medium text-slate-600">Número / instância</label>
                    <select id="inbox-instance" name="instance_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Todos</option>
                        @foreach ($instances as $instance)
                            <option value="{{ $instance->id }}" @selected((string) $instance->id === $instanceId)>{{ $instance->label }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="inbox-queue" class="block text-xs font-medium text-slate-600">Fila</label>
                    <select id="inbox-queue" name="queue" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Todas as conversas</option>
                        <option value="pending_human" @selected(($queue ?? '') === 'pending_human')>Aguardando humano</option>
                    </select>
                </div>

                <div class="flex items-center justify-between gap-2">
                    <button type="submit" class="rounded-lg bg-slate-800 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-700">
                        Filtrar
                    </button>
                    @if ($search !== '' || $operatorId !== '' || $categoryId !== '' || $instanceId !== '' || ($queue ?? '') !== '')
                        <a href="{{ route('web.whatsapp.inbox') }}" class="text-xs font-medium text-slate-500 hover:text-slate-800">Limpar filtros</a>
                    @endif
                </div>
            </form>

            <div data-sidebar data-sidebar-url="{{ route('web.whatsapp.inbox.sidebar') }}" data-selected-id="{{ $selected?->id ?? 0 }}" data-selected-instance-id="{{ $selectedInstanceId ?? 0 }}" data-q="{{ $search }}" data-operator-id="{{ $operatorId }}" data-category-id="{{ $categoryId }}" data-instance-id="{{ $instanceId }}" data-queue="{{ $queue ?? '' }}">
                @include('whatsapp._sidebar_list', ['contacts' => $contacts, 'selected' => $selected, 'selectedInstanceId' => $selectedInstanceId])
            </div>
        </section>

        <section class="flex h-[75vh] min-h-[32rem] flex-col overflow-hidden rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
            @if ($selected)
                @php($selectedInstance = $instances->firstWhere('id', $selectedInstanceId))
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-4 sm:px-6">
                    <div class="min-w-0">
                        <h2 class="truncate text-base font-semibold text-slate-900">{{ $selected->name }}</h2>
                        <p class="truncate text-xs text-slate-500">
                            {{ $selected->whatsapp }}
                            @if ($selectedInstance)
                                · via {{ $selectedInstance->label }}
                            @endif
                            @if ($selected->company)
                                · {{ $selected->company->trade_name }}
                            @endif
                            @if ($selected->customerCategory)
                                · {{ $selected->customerCategory->name }}
                            @endif
                            @if ($selected->assignedUser)
                                · Responsável: {{ $selected->assignedUser->name }}
                            @endif
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($currentAttendance?->isPendingHuman())
                            <span class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 ring-1 ring-amber-200">
                                Aguardando atendimento humano
                            </span>
                        @elseif ($currentAttendance)
                            <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200">
                                Em atendimento @if ($currentAttendance->operator) - {{ $currentAttendance->operator->name }} @endif
                            </span>
                        @else
                            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">Sem atendimento ativo</span>
                        @endif

                        @can('assign', $selected)
                            @unless ($currentAttendance && $currentAttendance->operator_id === auth()->id())
                                <form method="POST" action="{{ route('web.whatsapp.inbox.assume', $selected) }}">
                                    @csrf
                                    @if ($selectedInstanceId)
                                        <input type="hidden" name="whatsapp_instance_id" value="{{ $selectedInstanceId }}">
                                    @endif
                                    <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                                        Assumir atendimento
                                    </button>
                                </form>
                            @endunless
                        @endcan

                        <a href="{{ route('web.contacts.show', $selected) }}" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-medium text-indigo-600 hover:bg-indigo-50">
                            Ver contato
                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H18v4.5M18 6l-7.5 7.5M18 13.5V18a1.5 1.5 0 01-1.5 1.5H6A1.5 1.5 0 014.5 18V7.5A1.5 1.5 0 016 6h4.5" />
                            </svg>
                        </a>
                    </div>
                </div>

                @if ($currentAttendance?->isPendingHuman())
                    <div class="mx-4 mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900 sm:mx-6">
                        <p class="text-sm font-semibold">Aguardando atendimento humano</p>
                        <p class="mt-1 text-xs text-amber-800">
                            {{ data_get($currentAttendance->metadata, 'summary') ?: 'Cliente aguardando atendimento humano.' }}
                        </p>
                        @if (data_get($currentAttendance->metadata, 'preview'))
                            <p class="mt-2 text-xs text-amber-700">
                                <span class="font-medium">Última mensagem do cliente:</span>
                                {{ data_get($currentAttendance->metadata, 'preview') }}
                            </p>
                        @endif
                        @if ($currentAttendance->started_at)
                            <p class="mt-2 text-[11px] text-amber-700">Solicitado em {{ $currentAttendance->started_at->format('d/m/Y H:i') }}</p>
                        @endif
                    </div>
                @endif

                <div class="flex min-h-0 flex-1 flex-col p-4 sm:p-6">
                    @include('whatsapp._conversation', [
                        'contact' => $selected,
                        'messages' => $messages,
                        'storeRoute' => $storeRoute,
                        'instances' => $instances,
                        'defaultInstanceId' => $defaultInstanceId,
                        'instanceId' => $selectedInstanceId,
                    ])
                </div>
            @else
                <div class="flex flex-1 flex-col items-center justify-center gap-2 p-8 text-center">
                    <span class="flex size-12 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 11.25a8.25 8.25 0 01-11.7 7.5L3.75 20.25l1.5-4.8a8.25 8.25 0 1115-4.2z" />
                        </svg>
                    </span>
                    <p class="text-sm font-medium text-slate-700">Selecione uma conversa</p>
                    <p class="text-sm text-slate-500">Escolha um contato na lista para ver o histórico e responder.</p>
                </div>
            @endif
        </section>
    </div>

    <script>
        (() => {
            const sidebar = document.querySelector('[data-sidebar]');
            if (!sidebar) return;
            let polling = false;
            let timer = null;
            let lastHtml = sidebar.innerHTML;
            const poll = async () => {
                if (polling || document.visibilityState !== 'visible') return;
                polling = true;
                try {
                    const url = new URL(sidebar.dataset.sidebarUrl, window.location.origin);
                    url.searchParams.set('q', sidebar.dataset.q || '');
                    url.searchParams.set('operator_id', sidebar.dataset.operatorId || '');
                    url.searchParams.set('customer_category_id', sidebar.dataset.categoryId || '');
                    url.searchParams.set('instance_id', sidebar.dataset.instanceId || '');
                    url.searchParams.set('queue', sidebar.dataset.queue || '');
                    url.searchParams.set('selected_id', sidebar.dataset.selectedId || '0');
                    url.searchParams.set('selected_instance_id', sidebar.dataset.selectedInstanceId || '0');
                    const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Skip-Loading': '1' }, credentials: 'same-origin' });
                    if (res.status === 401 || res.status === 419) { window.location.reload(); return; }
                    if (!res.ok) return;
                    const data = await res.json();
                    if (typeof data.html === 'string' && data.html !== lastHtml) {
                        sidebar.innerHTML = data.html;
                        lastHtml = data.html;
                    }
                } catch (_) {}
                finally { polling = false; }
            };
            const start = () => { if (!timer) timer = setInterval(poll, 10000); };
            const stop = () => { if (timer) { clearInterval(timer); timer = null; } };
            document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { poll(); start(); } else stop(); });
            start();
        })();
    </script>
@endsection
