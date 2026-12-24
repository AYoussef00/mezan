<?php

namespace App\Actions\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\TaxAgency;
use App\Services\Accounting\SystemAccountProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deletes an account that carries no transactions and has no sub-accounts —
 * system accounts included. Anything posting needs later (AR, AP, tax payable…)
 * is recreated on first use by {@see SystemAccountProvisioner}.
 *
 * The deleted row keeps its history but gives up its code, so the company can
 * reuse the number straight away (codes are unique per company, deleted rows
 * included). Defaults that pointed at it are cleared so nothing posts to it.
 */
final class DeleteAccount
{
    private const COMPANY_DEFAULT_COLUMNS = [
        'default_inventory_asset_account_id',
        'default_cogs_account_id',
        'exchange_gain_loss_account_id',
        'unrealized_gain_loss_account_id',
    ];

    /**
     * @throws ValidationException
     */
    public function handle(Account $account): void
    {
        $refusal = match (true) {
            $account->children()->exists() => __('Delete or move its sub-accounts first.'),
            $account->journalLines()->exists() => __('This account has transactions; deactivate or freeze it instead.'),
            $this->isForeignCurrencyControl($account) => __('This account is a foreign-currency control account; it cannot be deleted while that currency is enabled.'),
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages(['account' => $refusal]);
        }

        DB::transaction(function () use ($account): void {
            TaxAgency::withoutGlobalScopes()
                ->where('company_id', $account->company_id)
                ->where('payable_account_id', $account->id)
                ->update(['payable_account_id' => null]);

            foreach (self::COMPANY_DEFAULT_COLUMNS as $column) {
                Company::withoutGlobalScopes()
                    ->whereKey($account->company_id)
                    ->where($column, $account->id)
                    ->update([$column => null]);
            }

            $account->forceFill(['code' => 'deleted-'.$account->id])->saveQuietly();
            $account->delete();
        });
    }

    private function isForeignCurrencyControl(Account $account): bool
    {
        return CompanyCurrency::withoutGlobalScopes()
            ->where('company_id', $account->company_id)
            ->where(fn ($q) => $q
                ->where('ar_account_id', $account->id)
                ->orWhere('ap_account_id', $account->id)
                ->orWhere('gain_loss_account_id', $account->id))
            ->exists();
    }
}
