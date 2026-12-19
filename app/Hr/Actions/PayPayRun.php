<?php

namespace App\Hr\Actions;

use App\Enums\AccountSubtype;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use App\Hr\Services\PayrollAccountResolver;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PayPayRun
{
    public function __construct(
        private readonly JournalPoster $poster,
        private readonly EntryNumberGenerator $entryNumbers,
        private readonly PayrollAccountResolver $accounts,
    ) {}

    public function handle(PayRun $payRun, int $bankAccountId): PayRun
    {
        return DB::transaction(function () use ($payRun, $bankAccountId): PayRun {
            $payRun->refresh();
            $payRun->load(['lines', 'company']);

            if ($payRun->status !== PayRunStatus::Finalized || $payRun->journal_entry_id === null) {
                throw ValidationException::withMessages([
                    'status' => __('Finalize the pay run before paying it.'),
                ]);
            }

            if ($payRun->paid_at !== null) {
                throw ValidationException::withMessages([
                    'status' => __('This pay run is already paid.'),
                ]);
            }

            $bank = Account::query()
                ->where('company_id', $payRun->company_id)
                ->whereKey($bankAccountId)
                ->where('subtype', AccountSubtype::Bank)
                ->first();

            if ($bank === null) {
                throw ValidationException::withMessages([
                    'bank_account_id' => __('Choose a bank account for this payment.'),
                ]);
            }

            if ($bank->children()->exists()) {
                throw ValidationException::withMessages([
                    'bank_account_id' => __('A line uses a parent account. Post to a sub-account instead.'),
                ]);
            }

            $net = (int) $payRun->lines->sum('net_cents');
            $accounts = $this->accounts->for($payRun->company);

            $entry = JournalEntry::create([
                'company_id' => $payRun->company_id,
                'entry_no' => $this->entryNumbers->next($payRun->company),
                'entry_date' => $payRun->pay_date->toDateString(),
                'memo' => 'Payroll payment '.$payRun->period_start->toDateString().' to '.$payRun->period_end->toDateString(),
                'source_type' => PayRun::class,
                'source_id' => $payRun->id,
            ]);

            $entry->lines()->create(['account_id' => $accounts['net_pay']->id, 'debit_cents' => $net, 'credit_cents' => 0, 'memo' => 'Net pay', 'line_order' => 0]);
            $entry->lines()->create(['account_id' => $bank->id, 'debit_cents' => 0, 'credit_cents' => $net, 'memo' => 'Payroll payment', 'line_order' => 1]);

            $this->poster->post($entry);

            $payRun->forceFill([
                'payment_journal_entry_id' => $entry->id,
                'bank_account_id' => $bank->id,
                'paid_at' => now(),
            ])->save();

            return $payRun->fresh(['lines.employeeProfile.contact']);
        });
    }
}
