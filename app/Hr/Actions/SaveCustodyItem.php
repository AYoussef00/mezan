<?php

namespace App\Hr\Actions;

use App\Hr\Models\CustodyItem;
use Illuminate\Support\Facades\DB;

final class SaveCustodyItem
{
    /**
     * @param  array{
     *   name: string,
     *   tag?: ?string,
     *   serial_number?: ?string,
     *   category?: ?string,
     *   asset_id?: ?int,
     *   is_active?: bool,
     *   notes?: ?string
     * }  $data
     */
    public function handle(array $data, ?CustodyItem $item = null): CustodyItem
    {
        return DB::transaction(function () use ($data, $item): CustodyItem {
            $item ??= new CustodyItem;
            $item->fill([
                'name' => trim($data['name']),
                'tag' => filled($data['tag'] ?? null) ? trim((string) $data['tag']) : null,
                'serial_number' => filled($data['serial_number'] ?? null) ? trim((string) $data['serial_number']) : null,
                'category' => filled($data['category'] ?? null) ? trim((string) $data['category']) : null,
                'asset_id' => $data['asset_id'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);
            $item->save();

            return $item->fresh();
        });
    }
}
