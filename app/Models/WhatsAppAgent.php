<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'name',
    'type',
    'provider',
    'is_active',
    'user_id',
    'model',
    'base_url',
    'api_key',
    'system_prompt',
    'fallback_message',
    'inactivity_minutes',
    'reply_when_no_human_attendance',
    'reply_when_human_inactive',
    'cooldown_seconds',
    'context_messages',
    'config',
])]
class WhatsAppAgent extends BaseModel
{
    use HasFactory;

    public const TYPE_SUPPORT = 'support';
    public const TYPE_PROSPECTING = 'prospecting';

    public const PROVIDER_RULES = 'rules';
    public const PROVIDER_GROQ = 'groq';
    public const PROVIDER_GEMINI = 'gemini';

    protected $table = 'whatsapp_agents';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'api_key' => 'encrypted',
            'inactivity_minutes' => 'integer',
            'reply_when_no_human_attendance' => 'boolean',
            'reply_when_human_inactive' => 'boolean',
            'cooldown_seconds' => 'integer',
            'context_messages' => 'integer',
            'config' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function activeGlobal(): ?self
    {
        return static::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->first();
    }

    public static function activeForType(string $type): ?self
    {
        return static::query()
            ->where('is_active', true)
            ->where('type', $type)
            ->orderBy('id')
            ->first();
    }
}
