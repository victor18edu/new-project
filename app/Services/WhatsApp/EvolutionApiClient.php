<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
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
     * Desconecta o número da instância mantendo o cadastro na Evolution.
     * A Evolution recusa o logout quando a instância já está desconectada.
     */
    public function logoutInstance(string $instance): void
    {
        $state = $this->instanceState($instance);

        if ($state === null || $state === 'close') {
            return;
        }

        $this->request()->delete($this->path("instance/logout/{$this->instanceName($instance)}"))->throw();
    }

    /**
     * Remove a instância da Evolution. O delete remoto já desconecta o número
     * quando necessário e exige que a instância exista.
     */
    public function deleteInstance(string $instance): void
    {
        if ($this->instanceState($instance) === null) {
            return;
        }

        $this->request()->delete($this->path("instance/delete/{$this->instanceName($instance)}"))->throw();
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
