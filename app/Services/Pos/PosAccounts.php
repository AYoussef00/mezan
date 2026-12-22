<?php

namespace App\Services\Pos;

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use Illuminate\Validation\ValidationException;

/**
 * System accounts the point of sale posts to. Created on first use under a
 * reserved code, and never silently swapped for a user account of the same
 * code with a different nature.
 */
final class PosAccounts
{
    public const OVER_SHORT = 'POS-OVERSHORT';

    public const CARD_CLEARING = 'POS-CARD';

    public static function overShort(Company $company): int
    {
        return self::system($company, self::OVER_SHORT, __('pos.accounts.over_short'), AccountType::Expense, AccountSubtype::OtherExpense);
    }

    public static function cardClearing(Company $company): int
    {
        return self::system($company, self::CARD_CLEARING, __('pos.accounts.card_clearing'), AccountType::Asset, AccountSubtype::CurrentAsset);
    }

    /** A drawer is real cash, so it is a bank-type account that deposits and registers can see. */
    public static function drawer(Company $company, string $registerCode, string $registerName): int
    {
        return self::system($company, 'POS-CASH-'.$registerCode, __('pos.accounts.drawer', ['name' => $registerName]), AccountType::Asset, AccountSubtype::Bank);
    }

    private static function system(Company $company, string $code, string $name, AccountType $type, AccountSubtype $subtype): int
    {
        $account = Account::withoutGlobalScopes()->withTrashed()->firstOrCreate([
            'company_id' => $company->id, 'code' => $code,
        ], [
            'name' => $name,
            'type' => $type,
            'subtype' => $subtype,
            'normal_balance' => $type->normalBalance(),
            'is_system' => true,
            'is_active' => true,
        ]);

        if (! $account->is_system || ! $account->is_active || $account->trashed()
            || $account->type !== $type || $account->subtype !== $subtype) {
            throw ValidationException::withMessages(['account' => __('pos.errors.system_account', ['code' => $code])]);
        }

        return (int) $account->id;
    }
}
