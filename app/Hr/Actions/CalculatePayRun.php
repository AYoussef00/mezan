<?php

namespace App\Hr\Actions;

use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\Contract;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\PayRun;
use App\Hr\Models\PayRunLine;
use App\Hr\Services\GosiCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CalculatePayRun
{
    public function __construct(private readonly GosiCalculator $gosi) {}

    public function handle(PayRun $payRun): PayRun
    {
        return DB::transaction(function () use ($payRun): PayRun {
            $payRun->refresh();

            if ($payRun->status === PayRunStatus::Finalized) {
                throw ValidationException::withMessages([
                    'status' => __('This pay run is finalized and cannot be recalculated.'),
                ]);
            }

            $periodStart = $payRun->period_start->toDateString();
            $periodEnd = $payRun->period_end->toDateString();

            $profiles = EmployeeProfile::query()
                ->with(['contact', 'contracts' => function ($q) use ($periodStart, $periodEnd) {
                    $q->where('is_active', true)
                        ->whereDate('starts_on', '<=', $periodEnd)
                        ->where(function ($q) use ($periodStart) {
                            $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $periodStart);
                        })
                        ->orderByDesc('starts_on');
                }])
                ->whereIn('employment_status', [
                    EmploymentStatus::Active->value,
                    EmploymentStatus::OnLeave->value,
                ])
                ->orderBy('id')
                ->get();

            PayRunLine::query()->where('pay_run_id', $payRun->id)->delete();

            foreach ($profiles as $profile) {
                /** @var Contract|null $contract */
                $contract = $profile->contracts->first();
                if ($contract === null) {
                    continue;
                }

                $basic = (int) ($contract->salary_cents ?? 0);
                $housing = (int) ($contract->housing_allowance_cents ?? 0);
                $transport = (int) ($contract->transport_allowance_cents ?? 0);
                $other = (int) ($contract->other_allowance_cents ?? 0);
                $gross = $basic + $housing + $transport + $other;
                $gosi = $this->gosi->forEmployee($profile, $basic, $housing, $payRun->pay_date);
                $net = $gross - $gosi['employee_cents'];
                $currency = $contract->currency ?: (app()->bound('current_company') ? app('current_company')->currency_code : 'SAR');

                PayRunLine::query()->create([
                    'pay_run_id' => $payRun->id,
                    'employee_profile_id' => $profile->id,
                    'contract_id' => $contract->id,
                    'basic_cents' => $basic,
                    'housing_allowance_cents' => $housing,
                    'transport_allowance_cents' => $transport,
                    'other_allowance_cents' => $other,
                    'gross_cents' => $gross,
                    'employee_gosi_cents' => $gosi['employee_cents'],
                    'employer_gosi_cents' => $gosi['employer_cents'],
                    'net_cents' => $net,
                    'currency' => $currency,
                    'snapshot' => [
                        'employee_name' => $profile->contact?->display_name,
                        'employee_number' => $profile->employee_number,
                        'national_id' => $profile->national_id,
                        'id_document_type' => $profile->id_document_type?->value,
                        'iban' => $profile->iban,
                        'bank_name' => $profile->bank_name,
                        'contract_title' => $contract->title,
                        'period_start' => $periodStart,
                        'period_end' => $periodEnd,
                        'pay_date' => $payRun->pay_date->toDateString(),
                        'gosi_scheme' => $gosi['scheme'],
                        'gosi_contributory_cents' => $gosi['contributory_cents'],
                        'earnings' => [
                            ['code' => 'basic', 'label' => 'Basic salary', 'cents' => $basic],
                            ['code' => 'housing', 'label' => 'Housing allowance', 'cents' => $housing],
                            ['code' => 'transport', 'label' => 'Transport allowance', 'cents' => $transport],
                            ['code' => 'other', 'label' => 'Other allowance', 'cents' => $other],
                        ],
                        'deductions' => [
                            ['code' => 'gosi_employee', 'label' => 'GOSI employee share', 'cents' => $gosi['employee_cents']],
                        ],
                        'employer_contributions' => [
                            ['code' => 'gosi_employer', 'label' => 'GOSI employer share', 'cents' => $gosi['employer_cents']],
                        ],
                    ],
                ]);
            }

            $payRun->forceFill(['status' => PayRunStatus::Calculated])->save();

            return $payRun->fresh(['lines.employeeProfile.contact']);
        });
    }
}
