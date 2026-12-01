<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;

class EvolutionApiGateway implements WhatsAppGateway
{
    public function __construct(private readonly EvolutionApiClient $client) {}

    public function send(string $instance, string $to, string $body): string
    {
        return $this->client->sendText($instance, $to, $body);
    }

    public function updateMessage(string $instance, string $id, string $remoteJid, string $number, string $body): void
    {
        $this->client->updateMessage($instance, $id, $remoteJid, $number, $body);
    }

    public function deleteForEveryone(string $instance, string $id, string $remoteJid, bool $fromMe): void
    {
        $this->client->deleteForEveryone($instance, $id, $remoteJid, $fromMe);
    }
}
