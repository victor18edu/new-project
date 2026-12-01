<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'label',
    'phone_number',
    'is_active',
    'status',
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
            'metadata' => 'array',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_instance_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(WhatsAppAttendance::class, 'whatsapp_instance_id');
    }

    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
