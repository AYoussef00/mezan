<?php

namespace App\Hr\Actions;

use App\Hr\Models\LeavePolicy;
use Illuminate\Support\Facades\DB;

final class SaveLeavePolicy
{
    /**
     * @param  array{name: string, code: string, annual_days?: int, is_paid?: bool, is_active?: bool}  $data
     */
    public function handle(array $data, ?LeavePolicy $policy = null): LeavePolicy
    {
        return DB::transaction(function () use ($data, $policy): LeavePolicy {
            $policy ??= new LeavePolicy;
            $policy->fill([
                'name' => trim($data['name']),
                'code' => strtoupper(trim($data['code'])),
                'annual_days' => (int) ($data['annual_days'] ?? 0),
                'is_paid' => (bool) ($data['is_paid'] ?? true),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $policy->save();

            return $policy->fresh();
        });
    }
}
