<?php

namespace App\Hr\Actions;

use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VoidPayRun
{
    public function __construct(private readonly JournalPoster $poster) {}

    public function handle(PayRun $payRun): PayRun
    {
        return DB::transaction(function () use ($payRun): PayRun {
            $payRun->refresh();
            $payRun->load('journalEntry');

            if ($payRun->status !== PayRunStatus::Finalized || $payRun->journal_entry_id === null) {
                throw ValidationException::withMessages([
                    'status' => __('Only a finalized unpaid pay run can be voided.'),
                ]);
            }

            if ($payRun->paid_at !== null) {
                throw ValidationException::withMessages([
                    'status' => __('A paid pay run cannot be voided.'),
                ]);
            }

            $this->poster->void($payRun->journalEntry, null, 'Void of payroll '.$payRun->id);

            $payRun->forceFill([
                'status' => PayRunStatus::Calculated,
                'journal_entry_id' => null,
                'posted_at' => null,
            ])->save();

            return $payRun->fresh(['lines.employeeProfile.contact']);
        });
    }
}
