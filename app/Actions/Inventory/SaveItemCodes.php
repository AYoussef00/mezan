<?php

namespace App\Actions\Inventory;

use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemUnit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Additive upserts: omitted packs/codes are retained; codes can be retired, never reassigned. */
final class SaveItemCodes
{
    public static function rules(): array
    {
        return [
            'base_unit' => ['nullable', 'string', 'max:40'],
            'units' => ['sometimes', 'array', 'list', 'max:50'],
            'units.*' => ['array:name,factor'],
            'units.*.name' => ['required', 'string', 'max:40', 'distinct:strict'],
            'units.*.factor' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/D'],
            'barcode' => ['nullable', 'string', 'max:48'],
            'barcode_type' => ['nullable', 'in:gtin,code128'],
            'barcodes' => ['sometimes', 'array', 'list', 'max:100'],
            'barcodes.*' => ['array:code,type,unit,is_active'],
            'barcodes.*.code' => ['required', 'string', 'max:48', 'distinct:strict'],
            'barcodes.*.type' => ['nullable', 'in:gtin,code128'],
            'barcodes.*.unit' => ['nullable', 'string', 'max:40'],
            'barcodes.*.is_active' => ['sometimes', 'boolean'],
        ];
    }

    public static function validateCode(string $code, ?string $type = null, string $field = 'barcode'): string
    {
        $standard = ctype_digit($code) && in_array(strlen($code), [8, 12, 13, 14], true);
        $type ??= $standard ? 'gtin' : 'code128';
        if ($type === 'gtin') {
            // GS1 check digit: from the right, weights including the check digit are 1,3,1,3…
            $sum = 0;
            foreach (str_split(strrev($code)) as $i => $digit) {
                $sum += (int) $digit * ($i % 2 ? 3 : 1);
            }
            if (! $standard || $sum % 10 !== 0) {
                throw ValidationException::withMessages([$field => __('inventory_barcodes.invalid_gtin')]);
            }
        } elseif ($type !== 'code128' || ! preg_match('/^[\x20-\x7E]{1,48}$/D', $code) || trim($code) !== $code) {
            throw ValidationException::withMessages([$field => __('inventory_barcodes.invalid_code')]);
        }

        return $type;
    }

    public function handle(Item $item, array $data): void
    {
        $data = Validator::make($data, self::rules())->validate();
        $codes = $data['barcodes'] ?? [];
        if (($data['barcode'] ?? '') !== '') {
            $codes[] = ['code' => $data['barcode'], 'type' => $data['barcode_type'] ?? null];
        }
        if (empty($data['units']) && empty($codes) && ($data['base_unit'] ?? '') === '') {
            return;
        }

        try {
            DB::transaction(function () use ($item, $data, $codes): void {
                $item = Item::where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->id);
                $units = $item->units->keyBy('name');
                $base = $item->baseUnitName();
                $name = trim($data['base_unit'] ?? '');
                if ($units->isEmpty()) {
                    $base = $name !== '' ? $name : ItemUnit::DEFAULT_NAME;
                    $units[$base] = $item->units()->create([
                        'company_id' => $item->company_id, 'name' => $base, 'factor' => 1, 'is_base' => true,
                    ]);
                } elseif ($name !== '' && $name !== $base) {
                    throw ValidationException::withMessages(['base_unit' => __('inventory_barcodes.immutable_unit')]);
                }

                foreach ($data['units'] ?? [] as $i => $row) {
                    $name = trim($row['name']);
                    if (isset($units[$name]) && bccomp($units[$name]->factor, (string) $row['factor'], 4) !== 0) {
                        throw ValidationException::withMessages(["units.$i.factor" => __('inventory_barcodes.immutable_unit')]);
                    }
                    $units[$name] ??= $item->units()->create([
                        'company_id' => $item->company_id, 'name' => $name, 'factor' => $row['factor'],
                    ]);
                }

                foreach ($codes as $i => $row) {
                    $field = isset($data['barcodes'][$i]) ? "barcodes.$i.code" : 'barcode';
                    $unit = $units->get($row['unit'] ?? $base);
                    if (! $unit) {
                        throw ValidationException::withMessages(["barcodes.$i.unit" => __('inventory_barcodes.unknown_unit')]);
                    }
                    $existing = ItemBarcode::where('company_id', $item->company_id)->where('code', $row['code'])->first();
                    $type = self::validateCode($row['code'], $row['type'] ?? $existing?->type, $field);
                    if ($existing) {
                        if ($existing->code !== $row['code'] || $existing->type !== $type || $existing->item_unit_id !== $unit->id) {
                            throw ValidationException::withMessages([$field => __('inventory_barcodes.in_use')]);
                        }
                        $existing->update(['is_active' => $row['is_active'] ?? $existing->is_active]);
                    } else {
                        $item->barcodes()->create([
                            'company_id' => $item->company_id, 'item_unit_id' => $unit->id,
                            'code' => $row['code'], 'type' => $type, 'is_active' => $row['is_active'] ?? true,
                        ]);
                    }
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['barcode' => __('inventory_barcodes.in_use')]);
        }
    }
}
