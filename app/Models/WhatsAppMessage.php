<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'contact_id',
    'whatsapp_instance_id',
    'user_id',
    'direction',
    'status',
    'provider_message_id',
    'body',
    'sent_at',
    'metadata',
])]
class WhatsAppMessage extends Model
{
    use SoftDeletes;

    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_OUTBOUND = 'outbound';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_READ = 'read';

    public const STATUS_FAILED = 'failed';

    public const STATUS_RECEIVED = 'received';

    /** Webhook statuses may arrive out of order; only higher ranks are applied. */
    public const STATUS_RANK = [
        self::STATUS_RECEIVED => 0,
        self::STATUS_QUEUED => 0,
        self::STATUS_SENT => 1,
        self::STATUS_DELIVERED => 2,
        self::STATUS_READ => 3,
        self::STATUS_FAILED => 4,
    ];

    /**
     * Messages can be edited or hidden from the conversation, but the original
     * text is kept in revisions. It intentionally does not extend BaseModel so
     * message bodies are not duplicated into the audit trail.
     */
    protected $table = 'whatsapp_messages';

    protected static function booted(): void
    {
        // Every conversation belongs to a number. Calls that predate the
        // multi-instance model (and legacy imports) fall back to the main
        // active instance instead of leaving the message unattributed.
        static::creating(function (WhatsAppMessage $message): void {
            if ($message->whatsapp_instance_id !== null) {
                return;
            }

            $fallbackName = (string) config('services.evolution.instance', 'crm');

            $message->whatsapp_instance_id = WhatsAppInstance::query()
                ->where('is_active', true)
                ->when($fallbackName !== '', fn ($query) => $query->orderByRaw('name = ? desc', [$fallbackName]))
                ->orderBy('id')
                ->value('id');
        });
    }

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'edited_at' => 'datetime',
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

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WhatsAppMessageRevision::class, 'message_id');
    }
}
