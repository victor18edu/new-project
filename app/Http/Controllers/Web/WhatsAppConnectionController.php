<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Jobs\ConfigureWhatsAppInstanceJob;
use App\Models\User;
use App\Models\WhatsAppInstance;
use App\Services\WhatsApp\EvolutionApiClient;
use App\Support\OperatorRole;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class WhatsAppConnectionController extends Controller
{
    public function __construct(private readonly EvolutionApiClient $client) {}

    public function index(): View
    {
        Gate::authorize('manage-whatsapp-connection');

        $instances = WhatsAppInstance::query()->with('owner:id,name')->orderBy('id')->get();
        $mapped = $this->connectionDataFor($instances);
        $default = $mapped[0] ?? null;

        return view('whatsapp.connection', [
            'instances' => $mapped,
            'owners' => User::query()
                ->whereIn('role', array_keys(OperatorRole::labels()))
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'role']),
            // Legacy view vars kept for backward compatibility.
            'state' => $default['state'] ?? 'not_found',
            'qr' => $default['qr'] ?? null,
            'instance' => $default['name'] ?? $this->defaultInstanceName(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        // Legacy: POST without label configures the default instance.
        if (! $request->filled('label') && ! $request->filled('name')) {
            $instance = $this->resolveOrCreateDefaultInstance();

            if ($instance->owner_id === null) {
                $instance->forceFill(['owner_id' => $request->user()->id])->save();
            }

            try {
                $this->dispatchConfigure($instance);
            } catch (Throwable $exception) {
                $this->logFailure('Falha ao iniciar a configuração da conexão do WhatsApp.', $exception, $instance);

                return redirect()->route('web.whatsapp.connection')
                    ->with('error', 'Não foi possível iniciar a configuração da conexão. Verifique os logs e tente novamente.');
            }

            return redirect()->route('web.whatsapp.connection')
                ->with('status', 'Configuração iniciada. O status do WhatsApp atualiza automaticamente.');
        }

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:191', 'regex:/^[a-z0-9][a-z0-9_-]*$/', 'unique:whatsapp_instances,name'],
            'owner_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->whereIn('role', array_keys(OperatorRole::labels()))
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
        ], [
            'label.required' => 'Informe um nome para a instância.',
            'name.regex' => 'O identificador deve usar apenas letras minúsculas, números, hífen ou underscore.',
            'name.unique' => 'Já existe uma instância com esse identificador.',
        ]);

        $name = $validated['name'] ?? Str::slug($validated['label'], '-');
        $name = $name !== '' ? $name : 'whatsapp-'.Str::lower(Str::random(6));

        if (WhatsAppInstance::query()->where('name', $name)->exists()) {
            return back()->withInput()->with('error', 'Já existe uma instância com esse identificador.');
        }

        $instance = WhatsAppInstance::create([
            'name' => $name,
            'label' => $validated['label'],
            'owner_id' => $validated['owner_id'] ?? null,
            'is_active' => true,
        ]);

        try {
            $this->dispatchConfigure($instance);
        } catch (Throwable $exception) {
            $this->logFailure('Falha ao iniciar a configuração da conexão do WhatsApp.', $exception, $instance);

            return redirect()->route('web.whatsapp.connection')
                ->with('error', 'Instância criada, mas não foi possível iniciar a configuração na Evolution. Verifique os logs e tente novamente.');
        }

        return redirect()->route('web.whatsapp.connection')
            ->with('status', 'Instância criada. A configuração está sendo concluída; o status atualiza automaticamente.');
    }

    public function updateOwner(Request $request, WhatsAppInstance $instance): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        $validated = $request->validate([
            'owner_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->whereIn('role', array_keys(OperatorRole::labels()))
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
        ]);

        $instance->forceFill(['owner_id' => $validated['owner_id'] ?? null])->save();

        return redirect()->route('web.whatsapp.connection')
            ->with('status', 'Responsável pelo número atualizado.');
    }

    public function configure(WhatsAppInstance $instance): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        try {
            $this->dispatchConfigure($instance);
        } catch (Throwable $exception) {
            $this->logFailure('Falha ao iniciar a configuração da conexão do WhatsApp.', $exception, $instance);

            return redirect()->route('web.whatsapp.connection')
                ->with('error', 'Não foi possível iniciar a configuração da instância. Verifique os logs e tente novamente.');
        }

        return redirect()->route('web.whatsapp.connection')
            ->with('status', 'Configuração iniciada. O status atualiza automaticamente.');
    }

    public function disconnect(WhatsAppInstance $instance): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        try {
            $disconnected = $this->client->logoutInstance($instance->name);
        } catch (Throwable $exception) {
            $this->logFailure('Falha ao desconectar o WhatsApp.', $exception, $instance);

            return redirect()->route('web.whatsapp.connection')
                ->with('error', 'Não foi possível desconectar o WhatsApp. Verifique os logs e tente novamente.');
        }

        // A Evolution não confirmou a desconexão: a sessão continua ativa.
        // Nunca marcar a instância como desconectada sem essa confirmação.
        if (! $disconnected) {
            $instance->forceFill([
                'status' => 'open',
                'disconnected_at' => null,
            ])->save();

            return redirect()->route('web.whatsapp.connection')
                ->with('error', 'A Evolution não confirmou a desconexão e a sessão continua conectada. Tente novamente. Se persistir, remova o dispositivo em WhatsApp → Dispositivos conectados.');
        }

        $instance->forceFill([
            'status' => 'close',
            'disconnected_at' => now(),
        ])->save();

        return redirect()->route('web.whatsapp.connection')
            ->with('status', 'WhatsApp desconectado. Use "Reconectar / gerar QR" para reconectar.');
    }

    public function destroy(WhatsAppInstance $instance): RedirectResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        try {
            $remoteDeleted = $this->client->deleteInstance($instance->name);
        } catch (Throwable $exception) {
            $this->logFailure('Falha ao excluir a instância do WhatsApp.', $exception, $instance);

            return redirect()->route('web.whatsapp.connection')
                ->with('error', 'Não foi possível excluir a instância do WhatsApp. Verifique os logs e tente novamente.');
        }

        $instance->delete();

        if (! $remoteDeleted) {
            return redirect()->route('web.whatsapp.connection')
                ->with('warning', 'Instância removida do CRM, mas a Evolution não confirmou a exclusão. Se ela ainda aparecer lá, reinicie a Evolution ou remova-a manualmente.');
        }

        return redirect()->route('web.whatsapp.connection')
            ->with('status', 'Instância do WhatsApp removida com sucesso.');
    }

    public function qr(?WhatsAppInstance $instance = null): JsonResponse
    {
        Gate::authorize('manage-whatsapp-connection');

        if ($instance === null) {
            $instance = WhatsAppInstance::query()->where('is_active', true)->orderBy('id')->first()
                ?? $this->resolveOrCreateDefaultInstance();
        }

        return response()->json($this->connectionData($instance));
    }

    /**
     * @return array{id: int, name: string, label: string, phone_number: string|null, is_active: bool, owner_id: int|null, owner_name: string|null, state: string, qr: string|null, stale: bool}
     */
    private function connectionData(WhatsAppInstance $instance): array
    {
        return $this->connectionDataFor(collect([$instance]))[0];
    }

    /**
     * @param  Collection<int, WhatsAppInstance>  $instances
     * @return list<array{id: int, name: string, label: string, phone_number: string|null, is_active: bool, owner_id: int|null, owner_name: string|null, state: string, qr: string|null, stale: bool}>
     */
    private function connectionDataFor(Collection $instances): array
    {
        if ($instances->isEmpty()) {
            return [];
        }

        $states = $this->client->instanceStates($instances->pluck('name')->all());

        // O QR só é solicitado para instâncias em "connecting". Essa chamada
        // inicia conexão na Evolution, então nunca deve ser automática para
        // instâncias desconectadas (inclusive quando o estado remoto está
        // desatualizado e ainda reporta "open").
        $qrCandidates = $instances
            ->filter(function (WhatsAppInstance $instance) use ($states): bool {
                if ($instance->disconnected_at !== null) {
                    return false;
                }

                $state = $states[$instance->name] ?? null;

                return $state !== null
                    && $state['error'] === null
                    && $state['state'] === 'connecting';
            })
            ->pluck('name')
            ->all();

        $qrCodes = $qrCandidates === [] ? [] : $this->client->qrCodes($qrCandidates);

        return $instances
            ->map(function (WhatsAppInstance $instance) use ($states, $qrCodes): array {
                $state = $states[$instance->name] ?? ['state' => null, 'error' => null];
                $qr = $qrCodes[$instance->name] ?? ['qr' => null, 'error' => null];

                if ($instance->disconnected_at !== null) {
                    if ($instance->status !== 'close') {
                        $instance->forceFill(['status' => 'close'])->save();
                    }

                    return $this->connectionPayload($instance, 'close', null);
                }

                if ($state['error'] !== null) {
                    $this->logFailure('Falha ao consultar o status do WhatsApp.', $state['error'], $instance);

                    return $this->connectionPayload($instance, $this->lastKnownState($instance), null, true);
                }

                if ($qr['error'] !== null) {
                    $this->logFailure('Falha ao consultar o QR Code do WhatsApp.', $qr['error'], $instance);

                    return $this->connectionPayload($instance, $this->lastKnownState($instance), null, true);
                }

                $stateValue = $state['state'] ?? 'not_found';

                if ($instance->status !== $stateValue) {
                    $instance->forceFill(['status' => $stateValue])->save();
                }

                return $this->connectionPayload(
                    $instance,
                    $stateValue,
                    $stateValue === 'connecting' ? $qr['qr'] : null,
                );
            })
            ->values()
            ->all();
    }

    /**
     * Mantém o último estado conhecido quando a Evolution está temporariamente
     * indisponível. Só retorna "error" quando a instância nunca teve um estado
     * confiável salvo.
     */
    private function lastKnownState(WhatsAppInstance $instance): string
    {
        return in_array($instance->status, ['open', 'close', 'connecting'], true)
            ? $instance->status
            : 'error';
    }

    /**
     * @return array{id: int, name: string, label: string, phone_number: string|null, is_active: bool, owner_id: int|null, owner_name: string|null, state: string, qr: string|null, stale: bool}
     */
    private function connectionPayload(WhatsAppInstance $instance, string $state, ?string $qr, bool $stale = false): array
    {
        return [
            'id' => $instance->id,
            'name' => $instance->name,
            'label' => $instance->label,
            'phone_number' => $instance->phone_number,
            'is_active' => $instance->is_active,
            'owner_id' => $instance->owner_id,
            'owner_name' => $instance->owner?->name,
            'state' => $state,
            'qr' => $qr,
            'stale' => $stale,
        ];
    }

    /**
     * A configuração na Evolution é feita pelo worker para não bloquear a tela.
     * Com a fila síncrona (testes) a exceção sobe e o erro é tratado aqui.
     */
    private function dispatchConfigure(WhatsAppInstance $instance): void
    {
        ConfigureWhatsAppInstanceJob::dispatch($instance->id);
    }

    private function resolveOrCreateDefaultInstance(): WhatsAppInstance
    {
        $name = $this->defaultInstanceName();

        return WhatsAppInstance::query()->firstOrCreate(
            ['name' => $name],
            ['label' => $name === 'crm' ? 'WhatsApp principal' : $name, 'is_active' => true],
        );
    }

    private function defaultInstanceName(): string
    {
        try {
            $name = WhatsAppInstance::query()->where('is_active', true)->orderBy('id')->value('name');

            if (is_string($name) && $name !== '') {
                return $name;
            }
        } catch (Throwable) {
            // Ignore DB lookup failures and fall back to config.
        }

        $fallback = (string) config('services.evolution.instance', 'crm');

        return $fallback !== '' ? $fallback : 'crm';
    }

    private function logFailure(string $message, Throwable $exception, ?WhatsAppInstance $instance = null): void
    {
        $context = [
            'exception' => $exception::class,
            'message' => mb_substr($exception->getMessage(), 0, 500),
        ];

        if ($instance) {
            $context['whatsapp_instance_id'] = $instance->id;
            $context['whatsapp_instance_name'] = $instance->name;
        }

        if ($exception instanceof RequestException) {
            $response = $exception->response;

            $context += [
                'status' => $response->status(),
                'url' => (string) $response->effectiveUri(),
                'body' => mb_substr($response->body(), 0, 500),
            ];
        }

        Log::error($message, $context);
    }
}
