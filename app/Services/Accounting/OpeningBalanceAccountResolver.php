<?php

namespace App\Services\Accounting;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;

/**
 * The one lookup for the Opening Balance Equity account. It is identified by
 * subtype + exact name — there is no dedicated flag — and non-profit charts
 * rename it, so every resolver must accept both {@see Account::OPENING_BALANCE_NAMES}.
 */
class OpeningBalanceAccountResolver
{
    public function resolve(int $companyId): ?Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('subtype', AccountSubtype::Equity->value)
            ->whereIn('name', Account::OPENING_BALANCE_NAMES)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * The Opening Balance Equity account, created when the company has none.
     */
    public function resolveOrFail(int $companyId): Account
    {
        return $this->resolve($companyId)
            ?? app(SystemAccountProvisioner::class)->openingBalanceEquity(Company::withoutGlobalScopes()->findOrFail($companyId));
    }
}
