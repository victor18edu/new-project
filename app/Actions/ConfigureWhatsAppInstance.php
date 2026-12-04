<?php

namespace App\Actions;

use App\Models\WhatsAppInstance;
use App\Services\WhatsApp\EvolutionApiClient;

final class ConfigureWhatsAppInstance
{
    public function __construct(private readonly EvolutionApiClient $client) {}

    /**
     * Garante que a instância exista na Evolution, com o webhook configurado e
     * a conexão iniciada explicitamente. Nunca reconecta sozinha: só é
     * executada quando o usuário cria ou reconfigura a instância.
     */
    public function handle(WhatsAppInstance $instance): void
    {
        $state = $this->client->instanceState($instance->name);

        if ($state === null) {
            $this->client->createInstance($instance->name);
        }

        $this->client->configureWebhook($instance->name);

        $shouldConnect = $instance->disconnected_at !== null || $state !== 'open';

        if ($shouldConnect) {
            $this->client->connectInstance($instance->name);
        }

        $instance->forceFill([
            'status' => $shouldConnect ? 'connecting' : 'open',
            'disconnected_at' => null,
        ])->save();
    }
}
