<?php

namespace App\Hr\Actions;

use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use App\Hr\Services\PayrollAccountResolver;
use App\Models\JournalEntry;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinalizePayRun
{
    public function __construct(
        private readonly JournalPoster $poster,
        private readonly EntryNumberGenerator $entryNumbers,
        private readonly PayrollAccountResolver $accounts,
    ) {}

    public function handle(PayRun $payRun): PayRun
    {
        return DB::transaction(function () use ($payRun): PayRun {
            $payRun->refresh();

            if ($payRun->status === PayRunStatus::Finalized) {
                return $payRun;
            }

            if ($payRun->status !== PayRunStatus::Calculated) {
                throw ValidationException::withMessages([
                    'status' => __('Calculate the pay run before finalizing it.'),
                ]);
            }

            $payRun->load(['lines', 'company']);

            if ($payRun->lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'status' => __('This pay run has no lines to finalize.'),
                ]);
            }

            $gross = (int) $payRun->lines->sum('gross_cents');
            $employeeGosi = (int) $payRun->lines->sum('employee_gosi_cents');
            $employerGosi = (int) $payRun->lines->sum('employer_gosi_cents');
            $net = (int) $payRun->lines->sum('net_cents');
            $accounts = $this->accounts->for($payRun->company);

            $entry = JournalEntry::create([
                'company_id' => $payRun->company_id,
                'entry_no' => $this->entryNumbers->next($payRun->company),
                'entry_date' => $payRun->pay_date->toDateString(),
                'memo' => 'Payroll '.$payRun->period_start->toDateString().' to '.$payRun->period_end->toDateString(),
                'source_type' => PayRun::class,
                'source_id' => $payRun->id,
            ]);

            $order = 0;
            $entry->lines()->create(['account_id' => $accounts['wages']->id, 'debit_cents' => $gross, 'credit_cents' => 0, 'memo' => 'Gross pay', 'line_order' => $order++]);
            if ($employerGosi > 0) {
                $entry->lines()->create(['account_id' => $accounts['employer_gosi']->id, 'debit_cents' => $employerGosi, 'credit_cents' => 0, 'memo' => 'Employer GOSI', 'line_order' => $order++]);
            }
            if ($employeeGosi + $employerGosi > 0) {
                $entry->lines()->create(['account_id' => $accounts['gosi_payable']->id, 'debit_cents' => 0, 'credit_cents' => $employeeGosi + $employerGosi, 'memo' => 'GOSI payable', 'line_order' => $order++]);
            }
            $entry->lines()->create(['account_id' => $accounts['net_pay']->id, 'debit_cents' => 0, 'credit_cents' => $net, 'memo' => 'Net pay payable', 'line_order' => $order]);

            $this->poster->post($entry);

            $payRun->forceFill([
                'status' => PayRunStatus::Finalized,
                'journal_entry_id' => $entry->id,
                'posted_at' => now(),
            ])->save();

            return $payRun->fresh(['lines.employeeProfile.contact']);
        });
    }
}
