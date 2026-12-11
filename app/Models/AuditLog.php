<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'user_id',
    'auditable_type',
    'auditable_id',
    'event',
    'old_values',
    'new_values',
    'ip_address',
    'user_agent',
])]
class AuditLog extends BaseModel
{
    protected $table = 'audit_logs';

    public const UPDATED_AT = null;

    /**
     * Attributes that must never be persisted or displayed in the audit trail.
     *
     * @var list<string>
     */
    public const SENSITIVE_ATTRIBUTES = [
        'password',
        'password_confirmation',
        'remember_token',
        'api_key',
        'access_token',
        'refresh_token',
        'token',
        'secret',
        'client_secret',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Remove sensitive attributes from a set of audit values.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function filterSensitiveValues(array $values): array
    {
        foreach (self::SENSITIVE_ATTRIBUTES as $attribute) {
            unset($values[$attribute]);
        }

        return $values;
    }

    protected function casts(): array
    {
        return [
            'auditable_id' => 'integer',
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
