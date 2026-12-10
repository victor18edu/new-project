<?php

namespace App\Jobs;

use App\Actions\SendWhatsAppMessage;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppProspect;
use App\Services\WhatsAppAgent\ProspectingMessageGenerator;
use App\Support\ProspectingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendProspectingMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $prospectId,
        public int $step = 0,
    ) {}

    public function handle(SendWhatsAppMessage $sender, ProspectingMessageGenerator $generator): void
    {
        $prospect = WhatsAppProspect::query()
            ->with(['contact.company', 'contact.assignedUser', 'instance', 'agent'])
            ->find($this->prospectId);

        if (! $prospect || $prospect->step !== $this->step || ! $prospect->isPending()) {
            return;
        }

        if ($prospect->opted_out_at !== null) {
            return;
        }

        // Any inbound reply means Leo conversation started; follow-ups must stop.
        if ($prospect->last_inbound_at !== null || $prospect->status === WhatsAppProspect::STATUS_HANDED_OFF) {
            return;
        }

        $agent = $prospect->agent ?: WhatsAppAgent::activeForType(WhatsAppAgent::TYPE_PROSPECTING);

        if (! $agent || ! $agent->is_active) {
            $this->pause($prospect, 'Agente de prospecção inativo.');

            return;
        }

        $settings = ProspectingSettings::fromAgent($agent);
        $instance = $prospect->instance;

        if (! $instance || ! $instance->isReadyToSend()) {
            $this->pause($prospect, 'Número de WhatsApp desconectado ou inativo. Conecte o número para retomar.');

            return;
        }

        $lock = Cache::lock("whatsapp-prospect-send:{$prospect->id}", 120);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->hasBlockingHumanAttendance($prospect)) {
                $this->pause($prospect, 'Aguardando atendimento humano.');

                return;
            }

            if (! $settings->isWithinBusinessHours()) {
                $this->reschedule($prospect, $settings->nextBusinessStart());

                return;
            }

            if ($this->dailyCapReached($prospect, $settings)) {
                $this->reschedule($prospect, $settings->nextBusinessStart(now()->addDay()));

                return;
            }

            $throttle = $this->throttleDelay($prospect, $settings);

            if ($throttle > 0) {
                $this->reschedule($prospect, now()->addSeconds($throttle));

                return;
            }

            $template = $this->templateFor($prospect, $agent, $settings, $generator);

            if ($template === null) {
                $this->finish($prospect);

                return;
            }

            $body = trim($settings->render($template, $prospect->contact));

            if ($body === '') {
                $this->finish($prospect);

                return;
            }

            $message = $sender->handle(
                $prospect->contact,
                mb_substr($body, 0, 4000),
                $this->resolveAgentUser($agent),
                $instance,
            );

            $message->forceFill([
                'metadata' => array_merge($message->metadata ?? [], [
                    'source' => 'prospecting_agent',
                    'agent_id' => $agent->id,
                    'prospect_id' => $prospect->id,
                    'batch_id' => $prospect->batch_id,
                    'step' => $this->step,
                ]),
            ])->save();

            $this->advance($prospect, $settings);
        } catch (Throwable $exception) {
            $this->fail($prospect, $exception);
        } finally {
            $lock->release();
        }
    }

    private function templateFor(
        WhatsAppProspect $prospect,
        WhatsAppAgent $agent,
        ProspectingSettings $settings,
        ProspectingMessageGenerator $generator,
    ): ?string {
        if ($this->step === 0) {
            $stored = data_get($prospect->metadata, 'first_message');

            if (is_string($stored) && trim($stored) !== '') {
                return $stored;
            }

            $useAi = (bool) data_get($prospect->metadata, 'use_ai', $settings->useAiForFirstMessage());

            if ($useAi) {
                $generated = $generator->generate(
                    $agent,
                    $prospect->contact,
                    $settings->render($settings->firstMessage(), $prospect->contact),
                );

                if (is_string($generated) && trim($generated) !== '') {
                    $metadata = $prospect->metadata ?? [];
                    $metadata['first_message'] = $generated;
                    $prospect->forceFill(['metadata' => $metadata])->save();

                    return $generated;
                }
            }

            return $settings->firstMessage();
        }

        $followUp = $settings->followUps()[$this->step - 1] ?? null;

        return is_array($followUp) ? (string) $followUp['message'] : null;
    }

    private function advance(WhatsAppProspect $prospect, ProspectingSettings $settings): void
    {
        $nextStep = $this->step + 1;
        $attempts = $prospect->attempts + 1;
        $nextFollowUp = $settings->followUps()[$nextStep - 1] ?? null;

        if ($nextFollowUp === null) {
            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_EXHAUSTED,
                'step' => $nextStep,
                'attempts' => $attempts,
                'last_sent_at' => now(),
                'next_send_at' => null,
                'error' => null,
            ])->save();

            return;
        }

        $when = now()->addHours((int) $nextFollowUp['delay_hours']);

        $prospect->forceFill([
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => $nextStep,
            'attempts' => $attempts,
            'last_sent_at' => now(),
            'next_send_at' => $when,
            'error' => null,
        ])->save();

        self::dispatch($prospect->id, $nextStep)->delay($when);
    }

    private function finish(WhatsAppProspect $prospect): void
    {
        $prospect->forceFill([
            'status' => WhatsAppProspect::STATUS_EXHAUSTED,
            'step' => $this->step + 1,
            'next_send_at' => null,
            'error' => null,
        ])->save();
    }

    private function reschedule(WhatsAppProspect $prospect, Carbon $when): void
    {
        if ($when->lessThanOrEqualTo(now())) {
            $when = now()->addMinute();
        }

        $prospect->forceFill([
            'status' => in_array($prospect->status, [WhatsAppProspect::STATUS_QUEUED, WhatsAppProspect::STATUS_ACTIVE], true)
                ? WhatsAppProspect::STATUS_ACTIVE
                : $prospect->status,
            'next_send_at' => $when,
        ])->save();

        if ($prospect->status === WhatsAppProspect::STATUS_ACTIVE) {
            self::dispatch($prospect->id, $this->step)->delay($when);
        }
    }

    private function pause(WhatsAppProspect $prospect, string $reason): void
    {
        $prospect->forceFill([
            'status' => WhatsAppProspect::STATUS_PAUSED,
            'next_send_at' => null,
            'error' => $reason,
        ])->save();
    }

    private function fail(WhatsAppProspect $prospect, Throwable $exception): void
    {
        $attempts = $prospect->attempts + 1;

        Log::warning('Falha ao enviar mensagem de prospecção.', [
            'prospect_id' => $prospect->id,
            'step' => $this->step,
            'error' => $exception->getMessage(),
        ]);

        if ($attempts >= 3) {
            $prospect->forceFill([
                'status' => WhatsAppProspect::STATUS_FAILED,
                'attempts' => $attempts,
                'next_send_at' => null,
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            return;
        }

        $when = now()->addMinutes(10);

        $prospect->forceFill([
            'attempts' => $attempts,
            'next_send_at' => $when,
            'error' => mb_substr($exception->getMessage(), 0, 500),
        ])->save();

        self::dispatch($prospect->id, $this->step)->delay($when);
    }

    private function hasBlockingHumanAttendance(WhatsAppProspect $prospect): bool
    {
        return WhatsAppAttendance::query()
            ->where('contact_id', $prospect->contact_id)
            ->where('whatsapp_instance_id', $prospect->whatsapp_instance_id)
            ->blockingAgent()
            ->exists();
    }

    private function dailyCapReached(WhatsAppProspect $prospect, ProspectingSettings $settings): bool
    {
        $local = now()->setTimezone($settings->timezone());
        $start = $local->copy()->startOfDay()->setTimezone((string) config('app.timezone', 'UTC'));
        $end = $local->copy()->endOfDay()->setTimezone((string) config('app.timezone', 'UTC'));

        $sentToday = WhatsAppMessage::query()
            ->where('whatsapp_instance_id', $prospect->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('metadata->source', 'prospecting_agent')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        return $sentToday >= $settings->dailyCap();
    }

    private function throttleDelay(WhatsAppProspect $prospect, ProspectingSettings $settings): int
    {
        $lastSentAt = WhatsAppMessage::query()
            ->where('whatsapp_instance_id', $prospect->whatsapp_instance_id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('metadata->source', 'prospecting_agent')
            ->latest('id')
            ->value('created_at');

        if ($lastSentAt === null) {
            return 0;
        }

        $elapsed = Carbon::parse($lastSentAt)->diffInSeconds(now());
        $remaining = $settings->intervalSeconds() - (int) $elapsed;

        return $remaining > 0 ? $remaining : 0;
    }

    private function resolveAgentUser(WhatsAppAgent $agent): User
    {
        if ($agent->user_id) {
            $user = User::query()->find($agent->user_id);

            if ($user) {
                return $user;
            }
        }

        $user = User::query()->firstOrCreate(
            ['email' => 'prospeccao-ia@local.test'],
            [
                'name' => $agent->name ?: 'Agente de Prospecção',
                'password' => str()->random(40),
                'role' => 'sales_rep',
                'is_active' => true,
            ],
        );

        $agent->forceFill(['user_id' => $user->id])->save();

        return $user;
    }
}
