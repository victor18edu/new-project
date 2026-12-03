<?php

namespace App\Jobs;

use App\Actions\ConfigureWhatsAppInstance;
use App\Models\WhatsAppInstance;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConfigureWhatsAppInstanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 15;

    public int $timeout = 90;

    public function __construct(public int $instanceId) {}

    public function handle(ConfigureWhatsAppInstance $action): void
    {
        $instance = WhatsAppInstance::query()->find($this->instanceId);

        if ($instance === null) {
            return;
        }

        $action->handle($instance);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Falha ao configurar a instância do WhatsApp.', [
            'whatsapp_instance_id' => $this->instanceId,
            'exception' => $exception ? $exception::class : null,
            'error' => $exception?->getMessage(),
        ]);
    }
}
