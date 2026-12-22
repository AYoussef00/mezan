<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\PosSessionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cashier shift on one register: opening float, every sale and drawer
 * movement in between, and the counted cash at close. The difference between
 * counted and expected cash posts to the over/short account.
 */
#[Fillable([
    'company_id', 'pos_register_id', 'client_uuid', 'status',
    'opened_by_user_id', 'closed_by_user_id', 'opened_at', 'closed_at',
    'opening_float_cents', 'opening_book_cents', 'expected_cash_cents', 'counted_cash_cents', 'difference_cents',
    'counted_breakdown', 'transfer_account_id', 'transfer_cents', 'closing_journal_entry_id', 'notes',
])]
class PosSession extends Model
{
    use BelongsToCompany;

    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'pos_register_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(SalesReceipt::class);
    }

    public function cashMovements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class);
    }

    public function isOpen(): bool
    {
        return $this->status === PosSessionStatus::Open;
    }

    protected function casts(): array
    {
        return [
            'status' => PosSessionStatus::class,
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_float_cents' => 'integer',
            'opening_book_cents' => 'integer',
            'expected_cash_cents' => 'integer',
            'counted_cash_cents' => 'integer',
            'difference_cents' => 'integer',
            'counted_breakdown' => 'array',
            'transfer_cents' => 'integer',
        ];
    }
}
