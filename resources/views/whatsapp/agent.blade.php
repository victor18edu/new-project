@extends('layouts.crm')

@section('title', 'Agente WhatsApp — '.config('app.name', 'Laravel'))

@section('header')
    <h1 class="truncate text-lg font-semibold text-slate-900">Agente WhatsApp (IA)</h1>
    <p class="text-sm text-slate-500">Resposta automática global para todos os números conectados</p>
@endsection

@section('content')
    <div class="mx-auto max-w-4xl space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('web.whatsapp.inbox') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                </svg>
                Voltar para a inbox
            </a>
            <a href="{{ route('web.whatsapp.connection') }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">Conexões WhatsApp</a>
        </div>

        <div class="flex w-fit gap-1 rounded-xl bg-slate-100 p-1 text-sm font-medium">
            <a href="{{ route('web.whatsapp.agent.edit') }}" class="rounded-lg bg-white px-3 py-2 text-slate-900 shadow-sm">Atendimento</a>
            <a href="{{ route('web.whatsapp.agent.prospecting.edit') }}" class="rounded-lg px-3 py-2 text-slate-600 hover:text-slate-900">Prospecção</a>
        </div>

        @if (session('status'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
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

        <form method="POST" action="{{ route('web.whatsapp.agent.update') }}" class="space-y-5">
            @csrf
            @method('PUT')

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-800">Configuração do agente</h2>
                        <p class="mt-1 text-sm text-slate-500">Um agente global que responde mensagens de todos os números. Padrão 100% grátis (regras locais).</p>
                    </div>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $agent->is_active)) class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                        Ativo
                    </label>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Nome do agente (remetente)</label>
                        <input name="name" value="{{ old('name', $agent->name) }}" required maxlength="100" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Provider</label>
                        <select name="provider" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="rules" @selected(old('provider', $agent->provider) === 'rules')>Regras locais (grátis, sem chave)</option>
                            <option value="groq" @selected(old('provider', $agent->provider) === 'groq')>Groq (free tier, precisa chave)</option>
                        </select>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Inatividade humana (min)</label>
                        <input type="number" min="1" max="1440" name="inactivity_minutes" value="{{ old('inactivity_minutes', $agent->inactivity_minutes ?? 15) }}" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <p class="mt-1 text-[11px] text-slate-400">Se o humano não responder por esse tempo, o agente pode assumir.</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Cooldown (segundos)</label>
                        <input type="number" min="0" max="3600" name="cooldown_seconds" value="{{ old('cooldown_seconds', $agent->cooldown_seconds ?? 60) }}" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Contexto (msgs)</label>
                        <input type="number" min="1" max="30" name="context_messages" value="{{ old('context_messages', $agent->context_messages ?? 10) }}" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                </div>

                <div class="flex flex-wrap gap-4">
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="reply_when_no_human_attendance" value="1" @checked(old('reply_when_no_human_attendance', $agent->reply_when_no_human_attendance)) class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                        Responder quando não houver atendimento humano
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="reply_when_human_inactive" value="1" @checked(old('reply_when_human_inactive', $agent->reply_when_human_inactive)) class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                        Responder quando atendimento humano estiver inativo (encerra por inatividade)
                    </label>
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">Mensagens e prompt</h2>
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Mensagem de fallback / padrão</label>
                    <textarea name="fallback_message" rows="3" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('fallback_message', $agent->fallback_message) }}</textarea>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Prompt do sistema (usado no modo Groq)</label>
                    <textarea name="system_prompt" rows="4" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Ex.: Você é um atendente virtual da empresa X...">{{ old('system_prompt', $agent->system_prompt) }}</textarea>
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">LLM (opcional / grátis por free tier)</h2>
                <p class="text-sm text-slate-500">Só necessário se o provider for Groq. Deixe em branco para usar a chave do <code>.env</code> (<code>GROQ_API_KEY</code>).</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Modelo</label>
                        <input name="model" value="{{ old('model', $agent->model) }}" placeholder="llama-3.1-8b-instant" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Base URL</label>
                        <input name="base_url" value="{{ old('base_url', $agent->base_url) }}" placeholder="https://api.groq.com/openai/v1" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">API Key (deixe em branco para manter a atual)</label>
                    <input type="password" name="api_key" autocomplete="new-password" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="gsk_...">
                </div>
            </section>

            <div class="flex items-center justify-end gap-3">
                <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2">
                    Salvar agente
                </button>
            </div>
        </form>
    </div>
@endsection
