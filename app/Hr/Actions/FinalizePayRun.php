<?php

namespace App\Hr\Actions;

use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinalizePayRun
{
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

            if (! $payRun->lines()->exists()) {
                throw ValidationException::withMessages([
                    'status' => __('This pay run has no lines to finalize.'),
                ]);
            }

            $payRun->forceFill(['status' => PayRunStatus::Finalized])->save();

            return $payRun->fresh(['lines.employeeProfile.contact']);
        });
    }
}
