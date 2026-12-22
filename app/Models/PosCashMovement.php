<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash put into ("in") or taken out of ("out") the drawer during a session. */
#[Fillable([
    'company_id', 'pos_session_id', 'client_uuid', 'direction', 'amount_cents',
    'account_id', 'reason', 'user_id', 'occurred_at', 'journal_entry_id',
])]
class PosCashMovement extends Model
{
    use BelongsToCompany;

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    public function signedCents(): int
    {
        return $this->direction === 'in' ? (int) $this->amount_cents : -(int) $this->amount_cents;
    }

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }
}
