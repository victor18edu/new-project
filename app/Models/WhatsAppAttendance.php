<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'contact_id',
    'whatsapp_instance_id',
    'operator_id',
    'assigned_by_id',
    'status',
    'started_at',
    'ended_at',
    'outcome_notes',
    'metadata',
])]
class WhatsAppAttendance extends BaseModel
{
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_PENDING_HUMAN = 'pending_human';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_TRANSFERRED = 'transferred';

    public const STATUS_LABELS = [
        self::STATUS_OPEN => 'Em andamento',
        self::STATUS_PENDING_HUMAN => 'Aguardando humano',
        self::STATUS_CLOSED => 'Encerrado',
        self::STATUS_TRANSFERRED => 'Transferido',
    ];

    protected $table = 'whatsapp_attendances';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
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

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_id');
    }

    #[Scope]
    protected function open(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    #[Scope]
    protected function pendingHuman(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING_HUMAN);
    }

    #[Scope]
    protected function blockingAgent(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_PENDING_HUMAN]);
    }

    public function isPendingHuman(): bool
    {
        return $this->status === self::STATUS_PENDING_HUMAN;
    }
}
