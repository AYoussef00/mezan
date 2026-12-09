<?php

namespace App\Hr\Actions;

use App\Hr\Models\Department;
use Illuminate\Support\Facades\DB;

final class SaveDepartment
{
    /**
     * @param  array{name: string, code?: ?string, is_active?: bool}  $data
     */
    public function handle(array $data, ?Department $department = null): Department
    {
        return DB::transaction(function () use ($data, $department): Department {
            $department ??= new Department;
            $department->fill([
                'name' => trim($data['name']),
                'code' => filled($data['code'] ?? null) ? trim((string) $data['code']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $department->save();

            return $department->fresh();
        });
    }
}
