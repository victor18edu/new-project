<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EvolutionApiClient
{
    private const TIMEOUT = 15;

    public function instanceState(string $instance): ?string
    {
        $response = $this->request()->get($this->path("instance/connectionState/{$this->instanceName($instance)}"));

        if ($response->notFound()) {
            return null;
        }

        $state = $response->throw()->json('instance.state');

        return is_string($state) && $state !== '' ? $state : null;
    }

    /**
     * Consulta o estado de várias instâncias em paralelo.
     *
     * @param  iterable<int, string>  $instances
     * @return array<string, array{state: string|null, error: Throwable|null}>
     */
    public function instanceStates(iterable $instances): array
    {
        $names = $this->uniqueInstanceNames($instances);

        if ($names === []) {
            return [];
        }

        try {
            $responses = $this->request()->pool(function (Pool $pool) use ($names): void {
                foreach ($names as $name) {
                    $this->configure($pool->as($name))
                        ->get($this->path("instance/connectionState/{$name}"));
                }
            });
        } catch (Throwable $exception) {
            return array_fill_keys($names, ['state' => null, 'error' => $exception]);
        }

        $states = [];

        foreach ($names as $name) {
            $states[$name] = $this->stateResult($responses[$name] ?? null);
        }

        return $states;
    }

    public function createInstance(string $instance): void
    {
        $this->request()->post($this->path('instance/create'), [
            'instanceName' => $this->instanceName($instance),
            'integration' => 'WHATSAPP-BAILEYS',
            'qrcode' => true,
        ])->throw();
    }

    /**
     * Inicia explicitamente a conexão da instância, gerando um novo QR Code.
     */
    public function connectInstance(string $instance): void
    {
        $this->request()->get($this->path("instance/connect/{$this->instanceName($instance)}"))->throw();
    }

    /**
     * Desconecta o número da instância mantendo o cadastro na Evolution.
     *
     * A operação é best-effort: a Evolution pode recusar o logout com 400
     * ("not connected") quando o estado local está defasado, responder 404
     * quando a instância já não existe, ou responder 500 depois de já ter
     * derrubado a sessão. Apenas erros de autenticação, configuração ou
     * transporte são propagados.
     *
     * Quando o logout falha de forma tolerável, o estado remoto é consultado
     * para confirmar se a sessão realmente caiu. Se a Evolution continuar
     * reportando a sessão conectada, o retorno é false e a instância não deve
     * ser marcada como desconectada localmente.
     *
     * @return bool true quando o número está desconectado (ou já estava);
     *              false quando a sessão remota continua conectada.
     */
    public function logoutInstance(string $instance): bool
    {
        $state = $this->instanceState($instance);

        if ($state === null || $state === 'close') {
            return true;
        }

        try {
            $this->request()->delete($this->path("instance/logout/{$this->instanceName($instance)}"))->throw();

            return true;
        } catch (RequestException $exception) {
            if ($this->isAlreadyDisconnectedResponse($exception)) {
                return true;
            }

            if (! $this->shouldIgnoreLogoutFailure($exception)) {
                throw $exception;
            }

            Log::warning('A Evolution não confirmou o logout; verificando o estado real da sessão.', [
                'whatsapp_instance' => $instance,
                'status' => $exception->response->status(),
                'body' => mb_substr($exception->response->body(), 0, 500),
            ]);
        }

        return $this->confirmedDisconnected($instance);
    }

    /**
     * Confirma no estado remoto se a sessão realmente foi encerrada.
     *
     * Uma sessão zumbi pode continuar reportando "open" depois de derrubada,
     * mas nesse caso a Evolution preenche `disconnectionReasonCode` ou
     * `disconnectionAt`. Já uma sessão realmente ativa reporta "open" sem
     * nenhuma evidência de desconexão.
     */
    private function confirmedDisconnected(string $instance): bool
    {
        $details = $this->instanceDetails($instance);

        if ($details === null) {
            return true;
        }

        $status = $details['connectionStatus'] ?? null;

        if ($status === 'close' || $status === 'connecting') {
            return true;
        }

        return filled($details['disconnectionReasonCode'] ?? null)
            || filled($details['disconnectionAt'] ?? null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function instanceDetails(string $instance): ?array
    {
        $response = $this->request()->get($this->path('instance/fetchInstances'), [
            'instanceName' => $this->instanceName($instance),
        ]);

        if ($response->notFound()) {
            return null;
        }

        $data = $response->throw()->json();

        if (! is_array($data)) {
            return null;
        }

        foreach ($data as $item) {
            if (is_array($item) && ($item['name'] ?? null) === $instance) {
                return $item;
            }
        }

        return null;
    }

    private function shouldIgnoreLogoutFailure(RequestException $exception): bool
    {
        if ($this->isAlreadyDisconnectedResponse($exception)) {
            return true;
        }

        $status = $exception->response->status();

        return $status === 404 || $status >= 500;
    }

    private function isAlreadyDisconnectedResponse(RequestException $exception): bool
    {
        return $exception->response->status() === 400
            && str_contains(mb_strtolower($exception->response->body()), 'not connected');
    }

    /**
     * Remove a instância da Evolution. O delete remoto já desconecta o número
     * quando necessário e exige que a instância exista.
     *
     * @return bool true quando a instância remota não existe mais; false quando
     *              a Evolution ainda reporta a instância após a tentativa.
     */
    public function deleteInstance(string $instance): bool
    {
        if ($this->instanceState($instance) === null) {
            return true;
        }

        try {
            $this->request()->delete($this->path("instance/delete/{$this->instanceName($instance)}"))->throw();

            return true;
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status === 404) {
                return true;
            }

            // O delete da Evolution pode falhar no logout de uma sessão zumbi.
            // Nesse caso o estado remoto é relido para confirmar se a instância
            // realmente continua existindo. Erros de autenticação e validação
            // continuam sendo propagados.
            if ($status !== 400 && $status < 500) {
                throw $exception;
            }
        }

        return $this->instanceState($instance) === null;
    }

    public function qrCode(string $instance): ?string
    {
        $response = $this->request()->get($this->path("instance/connect/{$this->instanceName($instance)}"));

        if ($response->notFound()) {
            return null;
        }

        $qr = $response->throw()->json('base64');

        if (! is_string($qr) || ! str_starts_with($qr, 'data:image/png;base64,')) {
            return null;
        }

        return $qr;
    }

    /**
     * Consulta o QR Code de várias instâncias em paralelo.
     *
     * @param  iterable<int, string>  $instances
     * @return array<string, array{qr: string|null, error: Throwable|null}>
     */
    public function qrCodes(iterable $instances): array
    {
        $names = $this->uniqueInstanceNames($instances);

        if ($names === []) {
            return [];
        }

        try {
            $responses = $this->request()->pool(function (Pool $pool) use ($names): void {
                foreach ($names as $name) {
                    $this->configure($pool->as($name))
                        ->get($this->path("instance/connect/{$name}"));
                }
            });
        } catch (Throwable $exception) {
            return array_fill_keys($names, ['qr' => null, 'error' => $exception]);
        }

        $codes = [];

        foreach ($names as $name) {
            $codes[$name] = $this->qrResult($responses[$name] ?? null);
        }

        return $codes;
    }

    public function configureWebhook(string $instance): void
    {
        $this->request()->post($this->path("webhook/set/{$this->instanceName($instance)}"), [
            'webhook' => [
                'enabled' => true,
                'url' => config('services.evolution.webhook_url'),
                'headers' => [
                    'X-Evolution-Token' => config('services.evolution.webhook_token'),
                ],
                'byEvents' => false,
                'base64' => false,
                'events' => ['MESSAGES_UPSERT', 'MESSAGES_UPDATE', 'MESSAGES_DELETE', 'MESSAGES_EDITED'],
            ],
        ])->throw();
    }

    public function sendText(string $instance, string $to, string $body): string
    {
        $response = $this->request()->post($this->path("message/sendText/{$this->instanceName($instance)}"), [
            'number' => ltrim($to, '+'),
            'text' => $body,
        ])->throw();

        $providerMessageId = $response->json('key.id');

        if (! is_string($providerMessageId) || $providerMessageId === '') {
            throw new RuntimeException('A Evolution não retornou o identificador da mensagem enviada.');
        }

        return $providerMessageId;
    }

    public function updateMessage(string $instance, string $id, string $remoteJid, string $number, string $body): void
    {
        $this->request()->post($this->path("chat/updateMessage/{$this->instanceName($instance)}"), [
            'number' => ltrim($number, '+'),
            'key' => [
                'remoteJid' => $remoteJid,
                'fromMe' => true,
                'id' => $id,
            ],
            'text' => $body,
        ])->throw();
    }

    public function deleteForEveryone(string $instance, string $id, string $remoteJid, bool $fromMe): void
    {
        $this->request()->delete($this->path("chat/deleteMessageForEveryone/{$this->instanceName($instance)}"), [
            'id' => $id,
            'remoteJid' => $remoteJid,
            'fromMe' => $fromMe,
        ])->throw();
    }

    private function request(): PendingRequest
    {
        return $this->configure(Http::createPendingRequest());
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        $url = config('services.evolution.url');
        $apiKey = config('services.evolution.api_key');

        if (blank($url) || blank($apiKey)) {
            throw new RuntimeException('Evolution API não está configurada.');
        }

        return $request
            ->baseUrl((string) $url)
            ->withHeaders(['apikey' => (string) $apiKey])
            ->withOptions(['verify' => config('services.evolution.verify', true)])
            ->connectTimeout(3)
            ->timeout(self::TIMEOUT);
    }

    /**
     * @param  iterable<int, string>  $instances
     * @return list<string>
     */
    private function uniqueInstanceNames(iterable $instances): array
    {
        $names = [];

        foreach ($instances as $instance) {
            $name = $this->instanceName((string) $instance);

            if (! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{state: string|null, error: Throwable|null}
     */
    private function stateResult(Response|Throwable|null $response): array
    {
        if ($response === null) {
            return ['state' => null, 'error' => new RuntimeException('A Evolution não retornou o estado da instância.')];
        }

        if ($response instanceof Throwable) {
            return ['state' => null, 'error' => $response];
        }

        if ($response->notFound()) {
            return ['state' => null, 'error' => null];
        }

        if ($response->failed()) {
            return ['state' => null, 'error' => new RequestException($response)];
        }

        $state = $response->json('instance.state');

        return [
            'state' => is_string($state) && $state !== '' ? $state : null,
            'error' => null,
        ];
    }

    /**
     * @return array{qr: string|null, error: Throwable|null}
     */
    private function qrResult(Response|Throwable|null $response): array
    {
        if ($response === null) {
            return ['qr' => null, 'error' => new RuntimeException('A Evolution não retornou o QR Code da instância.')];
        }

        if ($response instanceof Throwable) {
            return ['qr' => null, 'error' => $response];
        }

        if ($response->notFound()) {
            return ['qr' => null, 'error' => null];
        }

        if ($response->failed()) {
            return ['qr' => null, 'error' => new RequestException($response)];
        }

        $qr = $response->json('base64');

        return [
            'qr' => is_string($qr) && str_starts_with($qr, 'data:image/png;base64,') ? $qr : null,
            'error' => null,
        ];
    }

    private function path(string $path): string
    {
        return '/'.ltrim($path, '/');
    }

    private function instanceName(string $instance): string
    {
        if ($instance === '') {
            throw new RuntimeException('Instância do WhatsApp não informada.');
        }

        return $instance;
    }
}
