@extends('layouts.crm')

@section('title', 'Auditoria — '.config('app.name', 'Laravel'))

@section('header')
    <h1 class="truncate text-lg font-semibold text-slate-900">Auditoria</h1>
    <p class="text-sm text-slate-500">Consulte o histórico de alterações registradas no sistema.</p>
@endsection

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-2xl font-semibold tracking-tight text-slate-900">Auditoria</h2>
            <p class="mt-1 text-sm text-slate-500">
                {{ $logs->total() }} {{ $logs->total() === 1 ? 'registro encontrado' : 'registros encontrados' }}.
            </p>
        </div>
    </div>

    <div class="rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
        <form method="GET" action="{{ route('web.audit-logs.index') }}" class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4 sm:p-5">
            <div class="w-full sm:w-52">
                <x-label for="user_id" value="Usuário" />
                <select id="user_id" name="user_id" class="mt-2 block w-full rounded-lg border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20">
                    <option value="">Todos</option>
                    @foreach ($users as $id => $name)
                        <option value="{{ $id }}" @selected($filters['user_id'] === (string) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="w-full sm:w-44">
                <x-label for="event" value="Evento" />
                <select id="event" name="event" class="mt-2 block w-full rounded-lg border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20">
                    <option value="">Todos</option>
                    @foreach ($events as $value => $label)
                        <option value="{{ $value }}" @selected($filters['event'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="w-full sm:w-52">
                <x-label for="auditable_type" value="Modelo" />
                <select id="auditable_type" name="auditable_type" class="mt-2 block w-full rounded-lg border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20">
                    <option value="">Todos</option>
                    @foreach ($models as $value => $label)
                        <option value="{{ $value }}" @selected($filters['auditable_type'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="w-full sm:w-40">
                <x-label for="from" value="De" />
                <x-input id="from" name="from" type="date" class="mt-2" :value="$filters['from']" />
            </div>

            <div class="w-full sm:w-40">
                <x-label for="to" value="Até" />
                <x-input id="to" name="to" type="date" class="mt-2" :value="$filters['to']" />
            </div>

            <x-button class="w-full sm:w-auto">Filtrar</x-button>

            @if (collect($filters)->contains(fn ($value) => $value !== ''))
                <a href="{{ route('web.audit-logs.index') }}" class="rounded-lg px-3 py-3 text-sm font-medium text-slate-500 hover:text-slate-700">Limpar</a>
            @endif
        </form>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[860px] text-left text-sm">
                <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-5 py-3">Data/hora</th>
                        <th class="px-5 py-3">Usuário</th>
                        <th class="px-5 py-3">Evento</th>
                        <th class="px-5 py-3">Modelo</th>
                        <th class="px-5 py-3">Registro</th>
                        <th class="px-5 py-3">IP</th>
                        <th class="px-5 py-3 text-right">Ações</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    @forelse ($logs as $log)
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-5 py-4 text-slate-600">{{ $log->created_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                            <td class="px-5 py-4">
                                <p class="font-medium text-slate-900">{{ $log->user?->name ?? 'Sistema' }}</p>
                                @if ($log->user?->email)
                                    <p class="text-xs text-slate-500">{{ $log->user->email }}</p>
                                @endif
                            </td>
                            <td class="px-5 py-4">
                                @php
                                    $badge = match ($log->event) {
                                        'created' => 'bg-emerald-50 text-emerald-700',
                                        'updated' => 'bg-indigo-50 text-indigo-700',
                                        'deleted' => 'bg-red-50 text-red-700',
                                        'status_changed' => 'bg-amber-50 text-amber-700',
                                        'note_added' => 'bg-slate-100 text-slate-700',
                                        default => 'bg-slate-100 text-slate-600',
                                    };
                                @endphp
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $badge }}">
                                    {{ $events[$log->event] ?? $log->event }}
                                </span>
                            </td>
                            <td class="px-5 py-4 text-slate-600">{{ $models[$log->auditable_type] ?? class_basename($log->auditable_type) }}</td>
                            <td class="px-5 py-4 text-slate-500">#{{ $log->auditable_id }}</td>
                            <td class="px-5 py-4 text-slate-500">{{ $log->ip_address ?? '—' }}</td>
                            <td class="px-5 py-4">
                                <div class="flex items-center justify-end">
                                    <a href="{{ route('web.audit-logs.show', $log) }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">Ver detalhes</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-10 text-center text-sm text-slate-500">
                                Nenhum registro encontrado com os filtros informados.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($logs->hasPages())
            <div class="border-t border-slate-200 px-5 py-4">
                {{ $logs->links() }}
            </div>
        @endif
    </div>
@endsection
