<?php

namespace App\Services\OpeningBalances;

use App\Concerns\BelongsToCompany;
use App\Models\Account;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Unposted source data. Contact amounts are signed in the contact's currency. */
#[Fillable([
    'company_id', 'opening_balance_state_id', 'kind', 'contact_id', 'bank_account_id',
    'amount_cents', 'currency_code', 'document_no', 'item_date', 'payee_name', 'description', 'memo',
])]
final class OpeningBalanceDetail extends Model
{
    use BelongsToCompany;

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    protected function casts(): array
    {
        return ['item_date' => 'immutable_date', 'amount_cents' => 'integer'];
    }
}
