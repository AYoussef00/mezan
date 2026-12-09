<?php

namespace App\Hr\Actions;

use App\Hr\Enums\ContractType;
use App\Hr\Models\Contract;
use App\Hr\Models\EmployeeProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveContract
{
    /**
     * @param  array{
     *   employee_profile_id: int,
     *   contract_type?: string,
     *   title?: ?string,
     *   starts_on: string,
     *   ends_on?: ?string,
     *   probation_ends_on?: ?string,
     *   salary_cents?: ?int,
     *   housing_allowance_cents?: ?int,
     *   transport_allowance_cents?: ?int,
     *   other_allowance_cents?: ?int,
     *   currency?: ?string,
     *   is_active?: bool,
     *   notes?: ?string
     * }  $data
     */
    public function handle(array $data, ?Contract $contract = null): Contract
    {
        return DB::transaction(function () use ($data, $contract): Contract {
            if (! EmployeeProfile::whereKey($data['employee_profile_id'])->exists()) {
                throw ValidationException::withMessages([
                    'employee_profile_id' => __('Select an HR employee profile.'),
                ]);
            }

            $type = ContractType::tryFrom((string) ($data['contract_type'] ?? ContractType::FullTime->value))
                ?? ContractType::FullTime;

            $money = static function (mixed $value): ?int {
                if ($value === null || $value === '') {
                    return null;
                }

                return max(0, (int) $value);
            };

            $contract ??= new Contract;
            $contract->fill([
                'employee_profile_id' => $data['employee_profile_id'],
                'contract_type' => $type,
                'title' => filled($data['title'] ?? null) ? trim((string) $data['title']) : null,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? null,
                'probation_ends_on' => $data['probation_ends_on'] ?? null,
                'salary_cents' => $money($data['salary_cents'] ?? null),
                'housing_allowance_cents' => $money($data['housing_allowance_cents'] ?? null),
                'transport_allowance_cents' => $money($data['transport_allowance_cents'] ?? null),
                'other_allowance_cents' => $money($data['other_allowance_cents'] ?? null),
                'currency' => filled($data['currency'] ?? null) ? strtoupper((string) $data['currency']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);
            $contract->save();

            return $contract->fresh(['employeeProfile.contact']);
        });
    }
}
