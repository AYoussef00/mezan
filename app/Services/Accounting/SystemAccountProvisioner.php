<?php

namespace App\Services\Accounting;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds the accounts posting depends on (AR, AP, tax payable, undeposited
 * funds, inventory, COGS, retained earnings, opening balance equity, employee
 * reimbursements) and creates any that are missing, the first time they are
 * needed. A company may start with an empty chart and delete any of these while
 * they carry no transactions; the next document that needs one recreates it
 * from the jurisdiction's template, under the next free code.
 */
class SystemAccountProvisioner
{
    public const EMPLOYEE_REIMBURSEMENTS_NAME = 'Employee Reimbursements Payable';

    /**
     * The home-currency system account of the given subtype.
     */
    public function ensure(Company $company, AccountSubtype $subtype): Account
    {
        return $this->findOrCreate(
            $company,
            fn () => $this->live($company)
                ->where('subtype', $subtype->value)
                ->whereNull('currency_code')
                ->where('is_system', true)
                ->orderBy('code')
                ->first(),
            fn (array $row) => $row['subtype'] === $subtype && ($row['is_system'] ?? false),
            $subtype,
            isSystem: true,
        );
    }

    public function employeeReimbursementsPayable(Company $company): Account
    {
        return $this->findOrCreate(
            $company,
            fn () => $this->live($company)->employeeReimbursementsPayable()->first(),
            fn (array $row) => $row['name'] === self::EMPLOYEE_REIMBURSEMENTS_NAME,
            AccountSubtype::CurrentLiability,
            isSystem: true,
            fallbackName: self::EMPLOYEE_REIMBURSEMENTS_NAME,
        );
    }

    public function openingBalanceEquity(Company $company): Account
    {
        return $this->findOrCreate(
            $company,
            fn () => $this->live($company)
                ->where('subtype', AccountSubtype::Equity->value)
                ->whereIn('name', Account::OPENING_BALANCE_NAMES)
                ->orderBy('id')
                ->first(),
            fn (array $row) => $row['subtype'] === AccountSubtype::Equity && in_array($row['name'], Account::OPENING_BALANCE_NAMES, true),
            AccountSubtype::Equity,
            isSystem: false,
            fallbackName: Account::OPENING_BALANCE_NAMES[0],
        );
    }

    /**
     * The payable account a tax agency posts to, attaching one when it has none:
     * the system tax-payable account if no other agency already uses it,
     * otherwise a new "<agency> Payable" account.
     */
    public function taxPayableFor(TaxAgency $agency): Account
    {
        $company = Company::withoutGlobalScopes()->findOrFail($agency->company_id);

        return DB::transaction(function () use ($agency, $company): Account {
            $agency = TaxAgency::withoutGlobalScopes()->lockForUpdate()->findOrFail($agency->id);

            if ($agency->payable_account_id !== null) {
                $current = $this->live($company)->find($agency->payable_account_id);

                if ($current !== null) {
                    return $current;
                }
            }

            $system = $this->live($company)
                ->where('subtype', AccountSubtype::TaxPayable->value)
                ->where('is_system', true)
                ->orderBy('code')
                ->first();

            $sharedWithAnother = $system !== null && TaxAgency::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('payable_account_id', $system->id)
                ->whereKeyNot($agency->id)
                ->exists();

            $account = match (true) {
                $system === null => $this->ensure($company, AccountSubtype::TaxPayable),
                $sharedWithAnother => $this->create($company, AccountSubtype::TaxPayable, '2210', $agency->name.' Payable', isSystem: false),
                default => $system,
            };

            $agency->forceFill(['payable_account_id' => $account->id])->save();

            return $account;
        });
    }

    /**
     * @param  \Closure(): ?Account  $find
     * @param  \Closure(array<string, mixed>): bool  $matchesTemplate
     */
    private function findOrCreate(
        Company $company,
        \Closure $find,
        \Closure $matchesTemplate,
        AccountSubtype $subtype,
        bool $isSystem,
        ?string $fallbackName = null,
    ): Account {
        if (($account = $find()) !== null) {
            return $account;
        }

        return DB::transaction(function () use ($company, $find, $matchesTemplate, $subtype, $isSystem, $fallbackName): Account {
            // Serialise concurrent first postings so only one creates the account.
            Company::withoutGlobalScopes()->whereKey($company->id)->lockForUpdate()->first();

            if (($account = $find()) !== null) {
                return $account;
            }

            $row = collect($company->jurisdiction->defaults()->coreAccounts())->first($matchesTemplate);

            return $this->create(
                $company,
                $subtype,
                $row['code'] ?? $this->seedCode($subtype),
                $row['name'] ?? $fallbackName ?? Locales::using('en', fn (): string => $subtype->label()),
                $isSystem,
                $row['description'] ?? null,
            );
        });
    }

    private function create(Company $company, AccountSubtype $subtype, string $desiredCode, string $name, bool $isSystem, ?string $description = null): Account
    {
        $previous = app()->bound('current_company') ? app('current_company') : null;
        app()->instance('current_company', $company);

        try {
            return Account::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'code' => $this->freeCode($company, $desiredCode),
                'name' => $name,
                'type' => $subtype->type(),
                'subtype' => $subtype,
                'normal_balance' => $subtype->type()->normalBalance(),
                'is_system' => $isSystem,
                'is_active' => true,
                'description' => $description,
            ]);
        } finally {
            if ($previous !== null) {
                app()->instance('current_company', $previous);
            } else {
                app()->forgetInstance('current_company');
            }
        }
    }

    /**
     * The desired code if free, else the next free number after it (1100 →
     * 1101 …), so a code the company reused for its own account is never taken.
     */
    private function freeCode(Company $company, string $desired): string
    {
        $taken = fn (string $code): bool => Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->exists();

        $code = $desired;

        for ($guard = 0; $guard < 1000 && $taken($code); $guard++) {
            $code = ctype_digit($desired)
                ? (string) ((int) $desired + $guard + 1)
                : $desired.'-'.($guard + 2);
        }

        return $code;
    }

    private function seedCode(AccountSubtype $subtype): string
    {
        return match ($subtype->type()->value) {
            'asset' => '1000',
            'liability' => '2000',
            'equity' => '3000',
            'income' => '4000',
            default => '5000',
        };
    }

    /**
     * @return Builder<Account>
     */
    private function live(Company $company)
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at');
    }
}
