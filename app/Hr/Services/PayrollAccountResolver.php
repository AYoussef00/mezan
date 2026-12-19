<?php

namespace App\Hr\Services;

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;

/**
 * Saudi payroll accounts. Existing companies receive any missing account on first posting.
 */
final class PayrollAccountResolver
{
    /**
     * @return array{wages: Account, employer_gosi: Account, gosi_payable: Account, net_pay: Account}
     */
    public function for(Company $company): array
    {
        return [
            'wages' => $this->ensure($company, '6350', 'Salaries and Wages', AccountSubtype::Expense),
            'employer_gosi' => $this->ensure($company, '6360', 'Employer GOSI Expense', AccountSubtype::Expense),
            'gosi_payable' => $this->ensure($company, '2310', 'GOSI Payable', AccountSubtype::CurrentLiability),
            'net_pay' => $this->ensure($company, '2320', 'Net Pay Payable', AccountSubtype::CurrentLiability),
        ];
    }

    private function ensure(Company $company, string $code, string $name, AccountSubtype $subtype): Account
    {
        $byName = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('name', $name)
            ->where('subtype', $subtype->value)
            ->first();

        if ($byName) {
            return $byName;
        }

        $existing = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->first();

        if ($existing && $existing->name === $name) {
            return $existing;
        }

        if ($existing) {
            $code = $this->freeCode($company, $code);
        }

        return Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => $code,
            'name' => $name,
            'subtype' => $subtype,
            'type' => $subtype->type(),
            'normal_balance' => $subtype->type()->normalBalance(),
            'is_active' => true,
        ]);
    }

    private function freeCode(Company $company, string $preferred): string
    {
        $code = (int) $preferred;

        while (Account::withoutGlobalScopes()->where('company_id', $company->id)->where('code', (string) $code)->exists()) {
            $code++;
        }

        return (string) $code;
    }
}
