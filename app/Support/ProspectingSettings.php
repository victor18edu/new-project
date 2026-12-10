<?php

namespace App\Support;

use App\Models\Contact;
use App\Models\WhatsAppAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Normalizes the prospecting agent configuration stored in the agent `config`
 * JSON column. Keeping the defaults here means the job, the settings screen and
 * the tests always agree on what an empty configuration means.
 */
final class ProspectingSettings
{
    public const DEFAULT_OPT_OUT_KEYWORDS = [
        'sair',
        'parar',
        'descadastrar',
        'remover',
        'cancelar',
        'quero parar',
        'quero sair',
        'pode parar',
        'não quero mais',
        'nao quero mais',
        'não me mande mais',
        'nao me mande mais',
        'pare de me enviar',
        'pare de mandar',
        'me remova',
        'me remove',
        'remover meu número',
        'remover meu numero',
        'cancelar mensagens',
    ];

    private const DEFAULTS = [
        'instance_id' => null,
        'first_message' => 'Olá, {primeiro_nome}! Tudo bem? Sou da equipe da {empresa} e queria conversar rapidamente com você.',
        'follow_ups' => [
            ['delay_hours' => 24, 'message' => 'Oi, {primeiro_nome}! Passando para saber se você chegou a ver minha mensagem.'],
            ['delay_hours' => 72, 'message' => 'Olá, {primeiro_nome}! Ainda faz sentido conversarmos?'],
            ['delay_hours' => 168, 'message' => 'Oi, {primeiro_nome}! Vou encerrar por aqui. Se quiser retomar depois, é só me chamar.'],
        ],
        'daily_cap' => 50,
        'interval_seconds' => 60,
        'business_hours' => [
            'days' => [1, 2, 3, 4, 5],
            'start' => '09:00',
            'end' => '18:00',
            'timezone' => 'America/Sao_Paulo',
        ],
        'use_ai_for_first_message' => false,
    ];

    /**
     * @param  array<string, mixed>  $values
     */
    private function __construct(private readonly array $values) {}

    public static function fromAgent(?WhatsAppAgent $agent): self
    {
        $config = is_array($agent?->config) ? $agent->config : [];

        return new self(self::normalize($config));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function normalize(array $config): array
    {
        $values = array_replace(self::DEFAULTS, $config);

        $businessHours = array_replace(
            self::DEFAULTS['business_hours'],
            is_array($config['business_hours'] ?? null) ? $config['business_hours'] : [],
        );

        $values['business_hours'] = [
            'days' => array_values(array_filter(array_map('intval', (array) ($businessHours['days'] ?? [])), static fn (int $day): bool => $day >= 1 && $day <= 7)),
            'start' => self::normalizeTime((string) ($businessHours['start'] ?? '09:00'), '09:00'),
            'end' => self::normalizeTime((string) ($businessHours['end'] ?? '18:00'), '18:00'),
            'timezone' => self::normalizeTimezone((string) ($businessHours['timezone'] ?? 'America/Sao_Paulo')),
        ];

        if ($values['business_hours']['days'] === []) {
            $values['business_hours']['days'] = self::DEFAULTS['business_hours']['days'];
        }

        $values['follow_ups'] = collect((array) ($config['follow_ups'] ?? self::DEFAULTS['follow_ups']))
            ->filter(static fn (mixed $item): bool => is_array($item) && filled($item['message'] ?? null))
            ->map(static fn (array $item): array => [
                'delay_hours' => max(1, min(720, (int) ($item['delay_hours'] ?? 24))),
                'message' => trim((string) $item['message']),
            ])
            ->values()
            ->all();

        if ($values['follow_ups'] === []) {
            $values['follow_ups'] = self::DEFAULTS['follow_ups'];
        }

        $values['daily_cap'] = max(1, min(500, (int) ($values['daily_cap'] ?? 50)));
        $values['interval_seconds'] = max(10, min(600, (int) ($values['interval_seconds'] ?? 60)));
        $values['instance_id'] = filled($values['instance_id'] ?? null) ? (int) $values['instance_id'] : null;
        $values['use_ai_for_first_message'] = (bool) ($values['use_ai_for_first_message'] ?? false);

        $keywords = $config['opt_out_keywords'] ?? self::DEFAULT_OPT_OUT_KEYWORDS;
        if (is_string($keywords)) {
            $keywords = explode(',', $keywords);
        }

        $values['opt_out_keywords'] = collect((array) $keywords)
            ->map(static fn (mixed $keyword): string => Str::of((string) $keyword)->lower()->squish()->toString())
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($values['opt_out_keywords'] === []) {
            $values['opt_out_keywords'] = self::DEFAULT_OPT_OUT_KEYWORDS;
        }

        return $values;
    }

    public function instanceId(): ?int
    {
        return $this->values['instance_id'];
    }

    public function firstMessage(): string
    {
        return (string) $this->values['first_message'];
    }

    /** @return list<array{delay_hours:int,message:string}> */
    public function followUps(): array
    {
        return array_values($this->values['follow_ups']);
    }

    public function dailyCap(): int
    {
        return (int) $this->values['daily_cap'];
    }

    public function intervalSeconds(): int
    {
        return (int) $this->values['interval_seconds'];
    }

    /** @return list<int> */
    public function businessDays(): array
    {
        return array_values($this->values['business_hours']['days']);
    }

    public function businessStart(): string
    {
        return (string) $this->values['business_hours']['start'];
    }

    public function businessEnd(): string
    {
        return (string) $this->values['business_hours']['end'];
    }

    public function timezone(): string
    {
        return (string) $this->values['business_hours']['timezone'];
    }

    /** @return list<string> */
    public function optOutKeywords(): array
    {
        return array_values($this->values['opt_out_keywords']);
    }

    public function useAiForFirstMessage(): bool
    {
        return (bool) $this->values['use_ai_for_first_message'];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->values;
    }

    public function isWithinBusinessHours(?Carbon $now = null): bool
    {
        $local = ($now ?? now())->copy()->setTimezone($this->timezone());

        if (! in_array($local->dayOfWeekIso, $this->businessDays(), true)) {
            return false;
        }

        [$startHour, $startMinute] = $this->timeParts($this->businessStart());
        [$endHour, $endMinute] = $this->timeParts($this->businessEnd());

        $start = $local->copy()->setTime($startHour, $startMinute);
        $end = $local->copy()->setTime($endHour, $endMinute);

        return $local->greaterThanOrEqualTo($start) && $local->lessThan($end);
    }

    /**
     * Counts elapsed minutes that fall inside configured business windows.
     * Used for Leo conversation timeout (e.g. 2 business hours).
     */
    public function businessMinutesElapsed(Carbon $from, ?Carbon $to = null): int
    {
        $cursor = $from->copy()->setTimezone($this->timezone());
        $end = ($to ?? now())->copy()->setTimezone($this->timezone());

        if ($cursor->greaterThanOrEqualTo($end)) {
            return 0;
        }

        [$startHour, $startMinute] = $this->timeParts($this->businessStart());
        [$endHour, $endMinute] = $this->timeParts($this->businessEnd());
        $minutes = 0;

        $day = $cursor->copy()->startOfDay();

        while ($day->lessThanOrEqualTo($end)) {
            if (in_array($day->dayOfWeekIso, $this->businessDays(), true)) {
                $windowStart = $day->copy()->setTime($startHour, $startMinute);
                $windowEnd = $day->copy()->setTime($endHour, $endMinute);

                $overlapStart = $cursor->greaterThan($windowStart) ? $cursor : $windowStart;
                $overlapEnd = $end->lessThan($windowEnd) ? $end : $windowEnd;

                if ($overlapStart->lessThan($overlapEnd)) {
                    $minutes += (int) $overlapStart->diffInMinutes($overlapEnd);
                }
            }

            $day = $day->addDay()->startOfDay();

            if ($day->greaterThan($end->copy()->startOfDay())) {
                break;
            }
        }

        return $minutes;
    }

    /**
     * Next moment a message may be sent, always returned in the application
     * timezone so it can be persisted safely.
     */
    public function nextBusinessStart(?Carbon $from = null): Carbon
    {
        $local = ($from ?? now())->copy()->setTimezone($this->timezone());
        [$startHour, $startMinute] = $this->timeParts($this->businessStart());
        [$endHour, $endMinute] = $this->timeParts($this->businessEnd());

        for ($offset = 0; $offset < 8; $offset++) {
            $day = $local->copy()->addDays($offset);

            if (! in_array($day->dayOfWeekIso, $this->businessDays(), true)) {
                continue;
            }

            $start = $day->copy()->setTime($startHour, $startMinute);
            $end = $day->copy()->setTime($endHour, $endMinute);

            if ($offset === 0) {
                if ($local->lessThan($start)) {
                    return $this->toAppTimezone($start);
                }

                if ($local->lessThan($end)) {
                    return $this->toAppTimezone($local);
                }

                continue;
            }

            return $this->toAppTimezone($start);
        }

        return $this->toAppTimezone($local->addWeek()->setTime($startHour, $startMinute));
    }

    public function render(string $template, Contact $contact): string
    {
        $contact->loadMissing(['company', 'assignedUser']);

        $firstName = trim((string) Str::of((string) $contact->name)->explode(' ')->first());

        return strtr($template, [
            '{nome}' => (string) $contact->name,
            '{primeiro_nome}' => $firstName !== '' ? $firstName : (string) $contact->name,
            '{empresa}' => (string) ($contact->company?->trade_name ?? $contact->company?->corporate_name ?? ''),
            '{responsavel}' => (string) ($contact->assignedUser?->name ?? ''),
            '{cidade}' => (string) ($contact->company?->city ?? ''),
        ]);
    }

    /**
     * A single word only counts as opt-out when it is the whole message, so
     * "vou parar na sua loja amanhã" never unsubscribes a lead. Explicit
     * phrases are accepted inside short sentences.
     */
    public function isOptOut(string $body): bool
    {
        $text = Str::of($body)->lower()->squish()->toString();
        $text = trim($text, " \t\n\r\0\x0B.,!?;:-()[]\"'");

        if ($text === '') {
            return false;
        }

        foreach ($this->optOutKeywords() as $keyword) {
            if (str_contains($keyword, ' ')) {
                if (mb_strlen($text) <= 60 && str_contains($text, $keyword)) {
                    return true;
                }

                continue;
            }

            if ($text === $keyword) {
                return true;
            }
        }

        return false;
    }

    private function toAppTimezone(Carbon $moment): Carbon
    {
        return $moment->copy()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /** @return array{0:int,1:int} */
    private function timeParts(string $time): array
    {
        [$hour, $minute] = array_pad(explode(':', $time), 2, '0');

        return [
            max(0, min(23, (int) $hour)),
            max(0, min(59, (int) $minute)),
        ];
    }

    private static function normalizeTime(string $value, string $fallback): string
    {
        return preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $fallback;
    }

    private static function normalizeTimezone(string $value): string
    {
        return in_array($value, timezone_identifiers_list(), true) ? $value : 'America/Sao_Paulo';
    }
}
