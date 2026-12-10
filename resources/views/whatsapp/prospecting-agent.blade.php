@extends('layouts.crm')

@section('title', 'Agente de prospecção — '.config('app.name', 'Laravel'))

@section('header')
    <h1 class="truncate text-lg font-semibold text-slate-900">Agente de prospecção (Leo)</h1>
    <p class="text-sm text-slate-500">Leo envia a 1ª mensagem, conversa e qualifica. Iris (atendimento) só entra após handoff com interesse específico.</p>
@endsection

@section('content')
    @php
        $followUps = $settings->followUps();
        $fallbackDelays = [24, 72, 168];

        while (count($followUps) < 3) {
            $followUps[] = [
                'delay_hours' => $fallbackDelays[count($followUps)] ?? 168,
                'message' => '',
            ];
        }

        $selectedDays = array_map('intval', (array) old('business_days', $settings->businessDays()));
        $dayLabels = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];
        $timezones = [
            'America/Sao_Paulo' => 'Brasília (America/Sao_Paulo)',
            'America/Manaus' => 'Manaus (America/Manaus)',
            'America/Belem' => 'Belém (America/Belem)',
            'America/Cuiaba' => 'Cuiabá (America/Cuiaba)',
            'America/Rio_Branco' => 'Rio Branco (America/Rio_Branco)',
        ];
    @endphp

    <div class="mx-auto max-w-4xl space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('web.whatsapp.prospecting.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-800">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                </svg>
                Ir para a prospecção
            </a>
            <a href="{{ route('web.whatsapp.agent.edit') }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">Agente de atendimento</a>
        </div>

        <div class="flex w-fit gap-1 rounded-xl bg-slate-100 p-1 text-sm font-medium">
            <a href="{{ route('web.whatsapp.agent.edit') }}" class="rounded-lg px-3 py-2 text-slate-600 hover:text-slate-900">Atendimento</a>
            <a href="{{ route('web.whatsapp.agent.prospecting.edit') }}" class="rounded-lg bg-white px-3 py-2 text-slate-900 shadow-sm">Prospecção</a>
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

        <form method="POST" action="{{ route('web.whatsapp.agent.prospecting.update') }}" class="space-y-5">
            @csrf
            @method('PUT')

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-800">Configuração do agente</h2>
                        <p class="mt-1 text-sm text-slate-500">Leo envia a 1ª mensagem e conduz a conversa. Follow-ups só saem se não houver resposta. A Iris não entra no meio da conversa; ela assume após o Leo identificar interesse explícito em produto(s) específico(s), ou quando o cliente voltar após 2h úteis sem resposta.</p>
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
                        <p class="mt-1 text-[11px] text-slate-400">Para conversa natural do Leo, use Groq.</p>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Número padrão</label>
                        <select name="instance_id" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Primeiro número disponível</option>
                            @foreach ($instances as $instance)
                                <option value="{{ $instance->id }}" @selected((string) old('instance_id', $settings->instanceId()) === (string) $instance->id)>
                                    {{ $instance->label ?: $instance->name }}
                                </option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-[11px] text-slate-400">Usado como padrão na tela de prospecção.</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Cooldown (segundos)</label>
                        <input type="number" min="0" max="3600" name="cooldown_seconds" value="{{ old('cooldown_seconds', $agent->cooldown_seconds ?? 60) }}" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <p class="mt-1 text-[11px] text-slate-400">Evita respostas duplicadas em sequência.</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Contexto (msgs)</label>
                        <input type="number" min="1" max="30" name="context_messages" value="{{ old('context_messages', $agent->context_messages ?? 10) }}" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <p class="mt-1 text-[11px] text-slate-400">Quantidade de mensagens recentes enviadas ao LLM.</p>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-800">Prompt e mensagens do Leo</h2>
                    <p class="mt-1 text-sm text-slate-500">Usado nas respostas do Leo (e na 1ª mensagem quando IA estiver ativa). O catálogo de serviços cadastrados e as regras de handoff para a Iris são anexados automaticamente pelo sistema.</p>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Prompt do sistema</label>
                    <textarea name="system_prompt" rows="10" maxlength="5000" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Ex.: Você é Leo, assistente de prospecção da Evolution...">{{ old('system_prompt', $agent->system_prompt) }}</textarea>
                    <p class="mt-1 text-[11px] text-slate-400">Se vazio, o sistema usa um prompt padrão de conversa/qualificação. Limite: 5000 caracteres.</p>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Mensagem de fallback</label>
                    <textarea name="fallback_message" rows="2" maxlength="2000" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Ex.: Posso te ajudar com qual dos nossos serviços?">{{ old('fallback_message', $agent->fallback_message) }}</textarea>
                    <p class="mt-1 text-[11px] text-slate-400">Usada quando a IA não retornar resposta.</p>
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">LLM (opcional / free tier)</h2>
                <p class="text-sm text-slate-500">Só necessário se o provider for Groq. Deixe em branco para usar a configuração do <code>.env</code> (<code>GROQ_API_KEY</code>).</p>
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

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">Mensagens</h2>
                <p class="text-sm text-slate-500">
                    Variáveis disponíveis: <code>{primeiro_nome}</code>, <code>{nome}</code>, <code>{empresa}</code>, <code>{responsavel}</code> e <code>{cidade}</code>.
                </p>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Primeira mensagem</label>
                    <textarea name="first_message" rows="4" required maxlength="2000" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('first_message', $settings->firstMessage()) }}</textarea>
                </div>

                <label class="inline-flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="use_ai_for_first_message" value="1" @checked(old('use_ai_for_first_message', $settings->useAiForFirstMessage())) class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                    <span>
                        Gerar a primeira mensagem com IA
                        <span class="block text-[11px] text-slate-400">Uma chamada por lead usando o modelo e a chave do agente de atendimento. Se falhar, usa o texto acima.</span>
                    </span>
                </label>

                <div class="space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Follow-ups</h3>
                    @foreach ($followUps as $index => $followUp)
                        <div class="grid gap-3 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200/70 sm:grid-cols-[7rem_1fr]">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-slate-600">Após (horas)</label>
                                <input type="number" min="1" max="720" name="follow_ups[{{ $index }}][delay_hours]" value="{{ old("follow_ups.{$index}.delay_hours", $followUp['delay_hours']) }}" required class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-slate-600">Mensagem {{ $index + 1 }}</label>
                                <textarea name="follow_ups[{{ $index }}][message]" rows="2" required maxlength="2000" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old("follow_ups.{$index}.message", $followUp['message']) }}</textarea>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">Ritmo e horário</h2>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Limite por dia (por número)</label>
                        <input type="number" min="1" max="500" name="daily_cap" value="{{ old('daily_cap', $settings->dailyCap()) }}" required class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Intervalo entre envios (segundos)</label>
                        <input type="number" min="10" max="600" name="interval_seconds" value="{{ old('interval_seconds', $settings->intervalSeconds()) }}" required class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                </div>

                <div>
                    <span class="mb-2 block text-xs font-medium text-slate-600">Dias de envio</span>
                    <div class="flex flex-wrap gap-3">
                        @foreach ($dayLabels as $value => $label)
                            <label class="inline-flex items-center gap-1.5 text-sm text-slate-700">
                                <input type="checkbox" name="business_days[]" value="{{ $value }}" @checked(in_array($value, $selectedDays, true)) class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Início</label>
                        <input type="time" name="business_start" value="{{ old('business_start', $settings->businessStart()) }}" required class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Fim</label>
                        <input type="time" name="business_end" value="{{ old('business_end', $settings->businessEnd()) }}" required class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Fuso horário</label>
                        <select name="timezone" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach ($timezones as $value => $label)
                                <option value="{{ $value }}" @selected(old('timezone', $settings->timezone()) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-xl shadow-slate-900/5 ring-1 ring-slate-200/80 sm:p-6 space-y-4">
                <h2 class="text-sm font-semibold text-slate-800">Opt-out</h2>
                <p class="text-sm text-slate-500">Quando o lead pedir para sair, a cadência é bloqueada para sempre e ele não volta a aparecer na lista.</p>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Palavras e frases de opt-out (separadas por vírgula)</label>
                    <textarea name="opt_out_keywords" rows="3" maxlength="1000" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('opt_out_keywords', implode(', ', $settings->optOutKeywords())) }}</textarea>
                    <p class="mt-1 text-[11px] text-slate-400">Palavras isoladas só contam quando são a mensagem inteira; frases contam dentro de mensagens curtas.</p>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-600">Confirmação enviada ao lead</label>
                    <textarea name="opt_out_confirmation" rows="2" maxlength="500" class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ old('opt_out_confirmation', data_get($agent->config, 'opt_out_confirmation', 'Pronto! Você não receberá mais mensagens de prospecção. Se precisar falar com a gente, é só chamar.')) }}</textarea>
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
