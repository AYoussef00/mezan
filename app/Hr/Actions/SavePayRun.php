<?php

namespace App\Hr\Actions;

use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SavePayRun
{
    /**
     * @param  array{
     *   period_start: string,
     *   period_end: string,
     *   pay_date: string,
     *   notes?: ?string
     * }  $data
     */
    public function handle(array $data, ?PayRun $payRun = null): PayRun
    {
        return DB::transaction(function () use ($data, $payRun): PayRun {
            if ($payRun !== null && $payRun->status === PayRunStatus::Finalized) {
                throw ValidationException::withMessages([
                    'period_start' => __('This pay run is finalized and cannot be edited.'),
                ]);
            }

            if ($data['period_end'] < $data['period_start']) {
                throw ValidationException::withMessages([
                    'period_end' => __('Period end must be on or after period start.'),
                ]);
            }

            $payRun ??= new PayRun;
            $payRun->fill([
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'pay_date' => $data['pay_date'],
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                'status' => $payRun->exists ? $payRun->status : PayRunStatus::Draft,
            ]);
            $payRun->save();

            return $payRun->fresh();
        });
    }
}
