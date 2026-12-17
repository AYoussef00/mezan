<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppChannel extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_channels';

    protected $fillable = [
        'company_id',
        'enabled',
        'phone_number_id',
        'display_phone',
        'access_token',
        'app_secret',
        'verify_token',
        'mode',
        'daily_limit',
        'status',
        'last_verified_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
            'verify_token' => 'encrypted',
            'daily_limit' => 'integer',
            'last_verified_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(WhatsAppConversation::class, 'company_id', 'company_id');
    }

    public function isReady(): bool
    {
        return $this->enabled
            && $this->phone_number_id !== null
            && $this->access_token !== null
            && $this->app_secret !== null;
    }
}
