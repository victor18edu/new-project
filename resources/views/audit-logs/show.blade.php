@extends('layouts.crm')

@section('title', 'Detalhes da auditoria — '.config('app.name', 'Laravel'))

@section('header')
    <h1 class="truncate text-lg font-semibold text-slate-900">Detalhes da auditoria</h1>
    <p class="text-sm text-slate-500">Consulte os valores registrados para esta alteração.</p>
@endsection

@section('content')
    <div class="max-w-5xl">
        <a href="{{ route('web.audit-logs.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
            </svg>
            Voltar para a auditoria
        </a>

        <div class="mt-4 rounded-2xl bg-white p-6 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-8">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-6">
                <div>
                    <h2 class="text-xl font-semibold tracking-tight text-slate-900">{{ $modelLabel }} #{{ $log->auditable_id }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ $eventLabel }} em {{ $log->created_at?->format('d/m/Y H:i:s') ?? '—' }}</p>
                </div>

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
                <span class="inline-flex rounded-full px-3 py-1 text-xs font-medium {{ $badge }}">{{ $eventLabel }}</span>
            </div>

            <dl class="mt-6 grid gap-x-6 gap-y-5 sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Usuário</dt>
                    <dd class="mt-1 text-sm text-slate-900">{{ $log->user?->name ?? 'Sistema' }}</dd>
                </div>

                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">E-mail</dt>
                    <dd class="mt-1 text-sm text-slate-900">{{ $log->user?->email ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Modelo</dt>
                    <dd class="mt-1 text-sm text-slate-900">{{ $modelLabel }}</dd>
                </div>

                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">ID do registro</dt>
                    <dd class="mt-1 text-sm text-slate-900">#{{ $log->auditable_id }}</dd>
                </div>

                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Endereço IP</dt>
                    <dd class="mt-1 text-sm text-slate-900">{{ $log->ip_address ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Data/hora</dt>
                    <dd class="mt-1 text-sm text-slate-900">{{ $log->created_at?->format('d/m/Y H:i:s') ?? '—' }}</dd>
                </div>

                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">User agent</dt>
                    <dd class="mt-1 break-words text-sm text-slate-900">{{ $log->user_agent ?? '—' }}</dd>
                </div>
            </dl>
        </div>

        <div class="mt-5 grid gap-5 lg:grid-cols-2">
            @foreach ([
                ['title' => 'Valores anteriores', 'values' => $oldValues],
                ['title' => 'Valores novos', 'values' => $newValues],
            ] as $section)
                <div class="rounded-2xl bg-white shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80">
                    <div class="border-b border-slate-200 px-5 py-4">
                        <h3 class="text-sm font-semibold text-slate-900">{{ $section['title'] }}</h3>
                    </div>

                    @if ($section['values'] === [])
                        <p class="px-5 py-8 text-center text-sm text-slate-500">Nenhum valor registrado.</p>
                    @else
                        <dl class="divide-y divide-slate-200">
                            @foreach ($section['values'] as $key => $value)
                                <div class="px-5 py-4">
                                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $key }}</dt>
                                    <dd class="mt-1 break-words text-sm text-slate-900">
                                        @if (is_bool($value))
                                            {{ $value ? 'Sim' : 'Não' }}
                                        @elseif (is_array($value))
                                            <pre class="mt-1 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs text-slate-700">{{ json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                        @elseif (is_null($value))
                                            <span class="text-slate-400">—</span>
                                        @else
                                            {{ $value }}
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endsection
