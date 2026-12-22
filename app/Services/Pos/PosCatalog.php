<?php

namespace App\Services\Pos;

use App\Enums\ItemType;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemCategory;
use App\Models\PaymentMethod;
use App\Models\PosRegister;
use App\Models\StockBalance;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Zatca\ZatcaCompanySettings;

/**
 * Everything a paired device needs to sell without the network: who it is,
 * what it sells and at what price and tax, how it can be paid, and where
 * its receipt numbering stands. Items without an income account are left
 * out because they could never post.
 */
final class PosCatalog
{
    /** @return array<string, mixed> */
    public static function bootstrap(Company $company, PosRegister $register, User $user): array
    {
        $register->loadMissing('warehouse', 'openSession');
        $zatca = ZatcaCompanySettings::for($company);

        return [
            'server_time' => now()->toIso8601String(),
            'company' => [
                'name' => $zatca->sellerName(),
                'brand' => $company->brandDisplayName(),
                'vat_number' => $zatca->vatNumber(),
                'address' => array_values(array_filter([
                    trim(($company->address_building_number ?? '').' '.($company->address_street_name ?: $company->address_line1 ?? '')),
                    trim(($company->address_district ?? '').' '.($company->address_city ?? '')),
                ])),
                'phone' => $company->phone,
                'logo_url' => $company->documentLogoUrl(),
                'currency' => $company->currency_code ?: 'SAR',
                'timezone' => $company->timezone ?: 'Asia/Riyadh',
            ],
            'register' => [
                'id' => $register->id,
                'name' => $register->name,
                'code' => $register->code,
                'paper_width' => $register->paper_width,
                'prices_include_tax' => $register->prices_include_tax,
                'receipt_footer' => $register->receipt_footer,
                'max_discount_pct' => (float) $register->max_discount_pct,
                'manager_pin' => $register->manager_pin_hash
                    ? ['hash' => $register->manager_pin_hash, 'salt' => $register->manager_pin_salt, 'iterations' => PosRegister::PIN_ITERATIONS]
                    : null,
                'last_sequence' => (int) $register->last_sequence,
                'warehouse' => $register->warehouse?->only(['id', 'code', 'name']),
            ],
            'session' => $register->openSession ? PosSessions::summary($register->openSession) : null,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'is_manager' => PosAccess::manages($user, $company),
            ],
            'payment_methods' => self::paymentMethods($company, $register),
            'tax_codes' => TaxCode::query()->where('company_id', $company->id)->where('is_active', true)
                ->orderBy('code')->get(['id', 'code', 'name', 'rate_basis_points'])
                ->map(fn (TaxCode $code) => [
                    'id' => $code->id, 'code' => $code->code, 'name' => $code->name,
                    'rate_basis_points' => (float) $code->rate_basis_points,
                ])->values(),
            'categories' => ItemCategory::query()->where('company_id', $company->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name'])->values(),
            'items' => self::items($company, $register),
            'barcodes' => ItemBarcode::query()->where('company_id', $company->id)->where('is_active', true)
                ->with('unit:id,factor,name')->get(['code', 'item_id', 'item_unit_id'])
                ->map(fn (ItemBarcode $barcode) => [
                    'code' => $barcode->code, 'item_id' => $barcode->item_id,
                    'factor' => (string) ($barcode->unit?->factor ?? '1'), 'unit' => $barcode->unit?->name,
                ])->values(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function paymentMethods(Company $company, PosRegister $register): array
    {
        return PaymentMethod::query()->where('company_id', $company->id)->where('is_active', true)
            ->whereIn('kind', ['cash', 'card', 'transfer'])->orderBy('id')->get()
            ->filter(fn (PaymentMethod $method) => $method->isCash() || $method->account_id)
            ->map(fn (PaymentMethod $method) => [
                'id' => $method->id,
                'name' => $method->displayName(),
                'kind' => $method->kind,
                'account_id' => $method->isCash() ? $register->cash_account_id : $method->account_id,
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private static function items(Company $company, PosRegister $register): array
    {
        $available = $register->warehouse_id
            ? StockBalance::query()->where('company_id', $company->id)->where('warehouse_id', $register->warehouse_id)
                ->get(['item_id', 'on_hand', 'reserved'])
                ->mapWithKeys(fn (StockBalance $balance) => [$balance->item_id => $balance->available()])
            : collect();

        return Item::query()->where('company_id', $company->id)->where('is_active', true)
            ->whereNotNull('income_account_id')
            ->where('type', '!=', ItemType::Bundle->value)
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'item_category_id', 'default_price_cents', 'default_tax_code_id', 'track_inventory'])
            ->map(fn (Item $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'category_id' => $item->item_category_id,
                'price_cents' => (int) $item->default_price_cents,
                'tax_code_id' => $item->default_tax_code_id,
                'track_inventory' => (bool) $item->track_inventory,
                'available' => $item->track_inventory ? (string) ($available[$item->id] ?? '0') : null,
            ])->values()->all();
    }
}
