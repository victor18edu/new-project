<?php

namespace App\Actions;

use App\Models\WhatsAppInstance;
use App\Services\WhatsApp\EvolutionApiClient;

final class ConfigureWhatsAppInstance
{
    public function __construct(private readonly EvolutionApiClient $client) {}

    /**
     * Garante que a instância exista na Evolution e com o webhook configurado.
     */
    public function handle(WhatsAppInstance $instance): void
    {
        if ($this->client->instanceState($instance->name) === null) {
            $this->client->createInstance($instance->name);
        }

        $this->client->configureWebhook($instance->name);
    }
}
