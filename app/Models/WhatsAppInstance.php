<?php

namespace App\Models;

use App\Support\OperatorRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'owner_id',
    'name',
    'label',
    'phone_number',
    'is_active',
    'status',
    'disconnected_at',
    'metadata',
])]
class WhatsAppInstance extends BaseModel
{
    use HasFactory;

    protected $table = 'whatsapp_instances';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'disconnected_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_instance_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(WhatsAppAttendance::class, 'whatsapp_instance_id');
    }

    /**
     * Managers can see every number. Everyone else only sees the number they
     * are responsible for.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if (OperatorRole::canViewAllConversations($user)) {
            return $query;
        }

        return $query->where('owner_id', $user->id);
    }

    public function isVisibleTo(User $user): bool
    {
        return OperatorRole::canViewAllConversations($user)
            || $this->owner_id === $user->id;
    }

    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * A number is ready to send only when it is active in the CRM and its
     * Evolution session is connected (not manually disconnected).
     */
    public function isReadyToSend(): bool
    {
        return $this->is_active
            && $this->status === 'open'
            && $this->disconnected_at === null;
    }
}
