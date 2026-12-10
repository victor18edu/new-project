<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'contact_id',
    'whatsapp_instance_id',
    'agent_id',
    'batch_id',
    'status',
    'step',
    'attempts',
    'next_send_at',
    'last_sent_at',
    'last_inbound_at',
    'opted_out_at',
    'error',
    'metadata',
])]
class WhatsAppProspect extends BaseModel
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REPLIED = 'replied';

    public const STATUS_OPTED_OUT = 'opted_out';

    public const STATUS_EXHAUSTED = 'exhausted';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_FAILED = 'failed';

    public const STATUS_HANDED_OFF = 'handed_off';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Na fila',
        self::STATUS_ACTIVE => 'Em cadência',
        self::STATUS_REPLIED => 'Respondeu',
        self::STATUS_OPTED_OUT => 'Opt-out',
        self::STATUS_EXHAUSTED => 'Encerrado',
        self::STATUS_PAUSED => 'Pausado',
        self::STATUS_FAILED => 'Falhou',
        self::STATUS_HANDED_OFF => 'Encaminhado',
    ];

    protected $table = 'whatsapp_prospects';

    protected function casts(): array
    {
        return [
            'step' => 'integer',
            'attempts' => 'integer',
            'next_send_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(WhatsAppInstance::class, 'whatsapp_instance_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAgent::class, 'agent_id');
    }

    /** Prospects that still have an outbound message to send. */
    #[Scope]
    protected function pending(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_QUEUED, self::STATUS_ACTIVE]);
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_ACTIVE], true);
    }

    public function isInLeoConversation(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->last_inbound_at !== null;
    }
}
