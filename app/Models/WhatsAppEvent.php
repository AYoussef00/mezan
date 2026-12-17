<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppEvent extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_events';

    protected $fillable = [
        'company_id',
        'wa_id',
        'provider_message_id',
        'event_type',
        'accepted',
        'reason',
    ];

    protected function casts(): array
    {
        return ['accepted' => 'boolean'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
