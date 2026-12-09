@extends('layouts.crm')

@section('title', 'Prospecção WhatsApp — '.config('app.name', 'Laravel'))

@section('header')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="truncate text-lg font-semibold text-slate-900">Prospecção WhatsApp</h1>
            <p class="text-sm text-slate-500">Selecione contatos e envie uma cadência; quando o lead responder, o atendimento assume</p>
        </div>

        <div class="flex items-center gap-2">
            <a href="{{ route('web.whatsapp.agent.prospecting.edit') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-indigo-600 shadow-sm ring-1 ring-slate-200 hover:bg-indigo-50">
                Configurar agente
            </a>
            <a href="{{ route('web.whatsapp.inbox') }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-slate-600 shadow-sm ring-1 ring-slate-200 hover:bg-slate-50">
                Conversas
            </a>
        </div>
    </div>
@endsection

@section('content')
    <div class="space-y-6">
        @if (session('status'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
        @endif

        @if (session('error'))
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
        @endif

        @if ($errors->any())
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <ul class="list-disc pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @unless ($agent->is_active)
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                O agente de prospecção está inativo. Ative em
                <a href="{{ route('web.whatsapp.agent.prospecting.edit') }}" class="font-semibold underline">Configurar agente</a>
                para iniciar novos envios.
            </div>
        @endunless

        @if (! $hasConnectedInstance)
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Nenhum número de WhatsApp conectado está disponível para envio.
                <a href="{{ route('web.whatsapp.connection') }}" class="font-semibold underline">Conecte um número</a>
                antes de iniciar a prospecção.
            </div>
        @endif

        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/80">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Na cadência</p>
                <p class="mt-1 text-2xl font-semibold text-slate-900">{{ $counts['pending'] }}</p>
            </div>
            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/80">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Responderam</p>
                <p class="mt-1 text-2xl font-semibold text-emerald-700">{{ $counts['replied'] }}</p>
            </div>
            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/80">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Opt-out</p>
                <p class="mt-1 text-2xl font-semibold text-red-700">{{ $counts['opted_out'] }}</p>
            </div>
            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/80">
                <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Encerrados</p>
                <p class="mt-1 text-2xl font-semibold text-slate-700">{{ $counts['exhausted'] }}</p>
            </div>
        </div>

        <section class="overflow-hidden rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
            <form method="GET" action="{{ route('web.whatsapp.prospecting.index') }}" class="grid gap-3 border-b border-slate-200 p-4 sm:grid-cols-2 lg:grid-cols-5">
                <div class="lg:col-span-2">
                    <label for="prospect-search" class="block text-xs font-medium text-slate-600">Contato</label>
                    <input id="prospect-search" type="search" name="q" value="{{ $search }}" placeholder="Nome, WhatsApp ou empresa" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>

                <div>
                    <label for="prospect-operator" class="block text-xs font-medium text-slate-600">Responsável</label>
                    <select id="prospect-operator" name="operator_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Todos</option>
                        @foreach ($operators as $id => $name)
                            <option value="{{ $id }}" @selected((string) $id === $operatorId)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="prospect-category" class="block text-xs font-medium text-slate-600">Categoria</label>
                    <select id="prospect-category" name="customer_category_id" class="mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Todas</option>
                        @foreach ($categories as $id => $name)
                            <option value="{{ $id }}" @selected((string) $id === $categoryId)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="flex items-end gap-2">
                    <button type="submit" class="rounded-lg bg-slate-800 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-700">
                        Filtrar
                    </button>
                    <a href="{{ route('web.whatsapp.prospecting.index') }}" class="text-xs font-medium text-slate-500 hover:text-slate-800">Limpar</a>
                </div>
            </form>

            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-slate-50 px-4 py-3">
                <div class="flex items-center gap-2 text-xs text-slate-500">
                    <span class="inline-flex items-center rounded-full bg-indigo-50 px-2 py-1 font-medium text-indigo-700">{{ $settings->intervalSeconds() }}s entre envios</span>
                    <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-1 font-medium text-slate-600">Limite {{ $settings->dailyCap() }}/dia</span>
                    <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-1 font-medium text-slate-600">{{ $settings->businessStart() }}–{{ $settings->businessEnd() }}</span>
                </div>
                <a href="{{ route('web.whatsapp.agent.prospecting.edit') }}" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">
                    IA na primeira mensagem: {{ $settings->useAiForFirstMessage() ? 'ativa' : 'desligada' }}
                </a>
            </div>

            <form method="POST" action="{{ route('web.whatsapp.prospecting.store') }}" x-data="{
                selected: [],
                all: @js($contacts->pluck('id')->values()),
                toggleAll(checked) { this.selected = checked ? [...this.all] : []; },
            }">
                @csrf

                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-sm text-slate-700">
                            <span x-text="selected.length"></span> selecionado(s)
                        </span>
                        <div class="flex items-center gap-2 text-xs text-slate-600">
                            <label class="inline-flex items-center gap-1.5">
                                <input type="checkbox" @change="toggleAll($event.target.checked)" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                Selecionar página
                            </label>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-end gap-3">
                        <div>
                            <label for="prospect-instance" class="block text-xs font-medium text-slate-600">Número de envio</label>
                            <select id="prospect-instance" name="instance_id" required class="mt-1 block w-56 rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                @forelse ($instances as $instance)
                                    <option value="{{ $instance->id }}" @selected((string) $instance->id === (string) $defaultInstanceId) @disabled(! $instance->isReadyToSend())>
                                        {{ $instance->label ?: $instance->name }}{{ $instance->isReadyToSend() ? '' : ' (desconectado)' }}
                                    </option>
                                @empty
                                    <option value="">Nenhum número ativo</option>
                                @endforelse
                            </select>
                            @if (! $hasConnectedInstance && $instances->isNotEmpty())
                                <p class="mt-1 text-[11px] text-amber-700">Os números listados estão sem conexão.</p>
                            @endif
                        </div>

                        <label class="inline-flex items-center gap-2 pb-2 text-sm text-slate-700">
                            <input type="checkbox" name="use_ai" value="1" @checked($settings->useAiForFirstMessage()) class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                            Gerar 1ª mensagem com IA
                        </label>

                        <button type="submit" @disabled(! $hasConnectedInstance) class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 disabled:cursor-not-allowed disabled:bg-slate-300">
                            Iniciar prospecção
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <tr>
                                <th class="w-10 px-4 py-3"></th>
                                <th class="px-4 py-3">Contato</th>
                                <th class="px-4 py-3">Empresa</th>
                                <th class="px-4 py-3">Responsável</th>
                                <th class="px-4 py-3">Categoria</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($contacts as $contact)
                                <tr class="hover:bg-slate-50/60">
                                    <td class="px-4 py-3">
                                        <input type="checkbox" name="contact_ids[]" value="{{ $contact->id }}" x-model="selected" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                    </td>
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-slate-900">{{ $contact->name }}</p>
                                        <p class="text-xs text-slate-500">{{ $contact->whatsapp }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-slate-600">
                                        {{ $contact->company?->trade_name ?? '—' }}
                                        @if ($contact->company?->city)
                                            <span class="block text-xs text-slate-400">{{ $contact->company->city }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-slate-600">{{ $contact->assignedUser?->name ?? '—' }}</td>
                                    <td class="px-4 py-3 text-slate-600">{{ $contact->customerCategory?->name ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">
                                        Nenhum contato disponível com WhatsApp e sem prospecção em andamento.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($contacts->hasPages())
                    <div class="border-t border-slate-200 px-4 py-3">
                        {{ $contacts->links() }}
                    </div>
                @endif

                <div class="flex items-center justify-between gap-3 border-t border-slate-200 bg-slate-50 px-4 py-3">
                    <p class="text-xs text-slate-500">
                        A cadência respeita horário comercial em {{ $settings->timezone() }}. Contatos em opt-out nunca voltam à lista.
                    </p>
                    <button type="submit" @disabled(! $hasConnectedInstance) class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 disabled:cursor-not-allowed disabled:bg-slate-300">
                        Iniciar prospecção
                    </button>
                </div>
            </form>
        </section>

        <section class="overflow-hidden rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
            <div class="border-b border-slate-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-800">Prospecções recentes</h2>
                <p class="text-xs text-slate-500">Acompanhe a cadência e pause contatos quando precisar.</p>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-4 py-3">Contato</th>
                            <th class="px-4 py-3">Etapa</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Número</th>
                            <th class="px-4 py-3">Próximo envio</th>
                            <th class="px-4 py-3">Último envio</th>
                            <th class="px-4 py-3 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($prospects as $prospect)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-4 py-3">
                                    <p class="font-medium text-slate-900">{{ $prospect->contact?->name ?? 'Contato removido' }}</p>
                                    <p class="text-xs text-slate-500">{{ $prospect->contact?->whatsapp }}</p>
                                    @if ($prospect->error)
                                        <p class="mt-1 text-xs text-red-600">{{ $prospect->error }}</p>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-600">
                                    {{ $prospect->step === 0 ? 'Primeira' : 'Follow-up '.$prospect->step }}
                                    <span class="block text-xs text-slate-400">{{ $prospect->attempts }} envio(s)</span>
                                </td>
                                <td class="px-4 py-3">
                                    <span @class([
                                        'rounded-full px-2 py-1 text-xs font-medium',
                                        'bg-indigo-50 text-indigo-700' => $prospect->isPending(),
                                        'bg-emerald-50 text-emerald-700' => $prospect->status === \App\Models\WhatsAppProspect::STATUS_REPLIED,
                                        'bg-red-50 text-red-700' => $prospect->status === \App\Models\WhatsAppProspect::STATUS_OPTED_OUT,
                                        'bg-amber-50 text-amber-700' => $prospect->status === \App\Models\WhatsAppProspect::STATUS_PAUSED,
                                        'bg-slate-100 text-slate-600' => in_array($prospect->status, [\App\Models\WhatsAppProspect::STATUS_EXHAUSTED, \App\Models\WhatsAppProspect::STATUS_FAILED], true),
                                    ])>
                                        {{ \App\Models\WhatsAppProspect::STATUS_LABELS[$prospect->status] ?? $prospect->status }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-slate-600">{{ $prospect->instance?->label ?: ($prospect->instance?->name ?? '—') }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ $prospect->next_send_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ $prospect->last_sent_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center justify-end gap-2">
                                        @if ($prospect->contact)
                                            <a href="{{ route('web.whatsapp.inbox.contact', $prospect->contact) }}" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Conversa</a>
                                        @endif

                                        @if ($prospect->isPending())
                                            <form method="POST" action="{{ route('web.whatsapp.prospecting.pause', $prospect) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs font-semibold text-amber-700 hover:bg-amber-100">Pausar</button>
                                            </form>
                                        @elseif ($prospect->status === \App\Models\WhatsAppProspect::STATUS_PAUSED)
                                            <form method="POST" action="{{ route('web.whatsapp.prospecting.resume', $prospect) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="rounded-lg bg-emerald-50 px-2.5 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-100">Retomar</button>
                                            </form>
                                        @endif

                                        <x-delete-button
                                            :action="route('web.whatsapp.prospecting.destroy', $prospect)"
                                            :form-id="'delete-prospect-'.$prospect->id"
                                            message="Remover este contato da prospecção? O histórico de mensagens é mantido."
                                            label="Remover"
                                            class="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50"
                                        />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-sm text-slate-500">
                                    Nenhuma prospecção iniciada ainda.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
