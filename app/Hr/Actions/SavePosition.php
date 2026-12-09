<?php

namespace App\Hr\Actions;

use App\Hr\Models\Department;
use App\Hr\Models\Position;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SavePosition
{
    /**
     * @param  array{title: string, department_id?: ?int, code?: ?string, is_active?: bool}  $data
     */
    public function handle(array $data, ?Position $position = null): Position
    {
        return DB::transaction(function () use ($data, $position): Position {
            $departmentId = $data['department_id'] ?? null;
            if ($departmentId !== null && ! Department::whereKey($departmentId)->exists()) {
                throw ValidationException::withMessages([
                    'department_id' => __('Selected department is invalid.'),
                ]);
            }

            $position ??= new Position;
            $position->fill([
                'title' => trim($data['title']),
                'department_id' => $departmentId,
                'code' => filled($data['code'] ?? null) ? trim((string) $data['code']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $position->save();

            return $position->fresh();
        });
    }
}
