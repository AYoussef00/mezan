<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\PosSessionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A checkout lane. One paired device sells on it at a time and numbers its
 * receipts "{code}-{sequence}", so offline devices never collide.
 */
#[Fillable([
    'company_id', 'name', 'code', 'warehouse_id', 'location_id', 'cash_account_id',
    'paper_width', 'prices_include_tax', 'receipt_footer', 'max_discount_pct',
    'device_label', 'paired_at', 'last_seen_at', 'last_sequence', 'is_active',
])]
#[Hidden(['device_token_hash', 'manager_pin_hash', 'manager_pin_salt'])]
class PosRegister extends Model
{
    use BelongsToCompany;

    public const PIN_ITERATIONS = 120000;

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'cash_account_id')->withoutGlobalScopes();
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(PosSession::class);
    }

    public function openSession(): HasOne
    {
        return $this->hasOne(PosSession::class)->where('status', PosSessionStatus::Open->value);
    }

    public function receiptNumber(int $sequence): string
    {
        return $this->code.'-'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
    }

    public function isPaired(): bool
    {
        return $this->device_token_hash !== null;
    }

    /**
     * The supervisor PIN is checked on the device while offline, so it is
     * stored as PBKDF2-SHA256 (the WebCrypto primitive) rather than bcrypt.
     */
    public function setManagerPin(?string $pin): void
    {
        if ($pin === null || $pin === '') {
            $this->forceFill(['manager_pin_hash' => null, 'manager_pin_salt' => null]);

            return;
        }

        $salt = bin2hex(random_bytes(16));
        $this->forceFill([
            'manager_pin_salt' => $salt,
            'manager_pin_hash' => self::hashPin($pin, $salt),
        ]);
    }

    public static function hashPin(string $pin, string $salt): string
    {
        return hash_pbkdf2('sha256', $pin, $salt, self::PIN_ITERATIONS, 64);
    }

    protected function casts(): array
    {
        return [
            'paper_width' => 'integer',
            'max_discount_pct' => 'decimal:2',
            'prices_include_tax' => 'boolean',
            'paired_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_sequence' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
