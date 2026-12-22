<?php

namespace App\Services\Migration\Importers;

use App\Enums\StockAdjustmentReason;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Services\Inventory\OpeningStock;
use App\Services\Migration\Csv\CsvParser;
use App\Services\Migration\ImportContext;
use App\Services\Migration\ImportResult;
use App\Services\Migration\QuickBooksMigrationService;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports opening on-hand inventory by building a single StockAdjustment
 * (reason=OpeningBalance) and posting it through the existing
 * StockAdjustmentPoster — which already routes the offset to OBE.
 *
 * Quantity and price refer to the stated pack. Convert both to base units
 * without silently changing inventory value in the opening journal.
 */
class InventoryOpeningBalanceImporter implements Importer
{
    public function __construct(
        protected CsvParser $parser,
        protected StockAdjustmentPoster $stockPoster,
    ) {}

    public function templateHeaders(): array
    {
        return ['sku', 'qty_on_hand', 'unit_cost', 'warehouse_code', 'barcode', 'unit'];
    }

    public function templateExampleRows(): array
    {
        return [
            ['sku' => 'WIDGET-001', 'qty_on_hand' => '50', 'unit_cost' => '12.50'],
            ['sku' => 'GADGET-002', 'qty_on_hand' => '12', 'unit_cost' => '85.00'],
        ];
    }

    public function preview(string $csvPath, ImportContext $ctx): ImportResult
    {
        return $this->run($csvPath, $ctx, true);
    }

    public function commit(string $csvPath, ImportContext $ctx): ImportResult
    {
        return $ctx->isFinalizing() || $ctx->isOpeningWorkspace()
            ? $this->run($csvPath, $ctx, false)
            : app(QuickBooksMigrationService::class)->stage('inventory_opening_balance', [$csvPath], $ctx);
    }

    protected function run(string $csvPath, ImportContext $ctx, bool $dryRun): ImportResult
    {
        $rows = $this->parser->parse($csvPath, ['qty_on_hand', 'unit_cost'], $this->templateHeaders());
        $errors = [];
        $preview = [];
        $createdIds = [];

        $items = Item::where('company_id', $ctx->company->id)->where('is_active', true)
            ->with(['units', 'barcodes' => fn ($q) => $q->where('is_active', true)])->get();
        $itemsBySku = $items->whereNotNull('sku')->groupBy('sku');
        $barcodes = $items->pluck('barcodes')->flatten(1)->keyBy('code');
        $items = $items->keyBy('id');
        $warehouses = [];

        $accepted = [];
        $totalValueCents = 0;

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2;
            $sku = $row['sku'];
            $qty = $row['qty_on_hand'] ?? '';
            $unitCostCents = CsvParser::parseCents($row['unit_cost']);

            if (($sku === null && $row['barcode'] === null) || $unitCostCents === null) {
                $errors[] = ['row' => $rowNum, 'message' => __('inventory_barcodes.required_columns')];

                continue;
            }

            if (! preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D', $qty) || $qty <= 0 || $unitCostCents < 0) {
                $errors[] = ['row' => $rowNum, 'message' => __('inventory_barcodes.invalid_amount')];

                continue;
            }

            $barcode = $barcodes->get($row['barcode']);
            $matches = $itemsBySku->get($sku);
            $item = $row['barcode'] !== null
                ? $items->get($barcode?->item_id)
                : ($matches?->count() === 1 ? $matches->first() : null);
            if (! $item || ($sku !== null && $item->sku !== $sku) || ! $item->track_inventory) {
                $errors[] = ['row' => $rowNum, 'message' => __('inventory_barcodes.invalid_item')];

                continue;
            }

            $unit = $barcode ? $item->units->find($barcode->item_unit_id) : $item->units->firstWhere('name', '===', $row['unit']);
            $name = $unit?->name ?? $item->baseUnitName();
            if (($barcode && ! $unit) || ($row['unit'] !== null && $row['unit'] !== $name)) {
                $errors[] = ['row' => $rowNum, 'message' => __('inventory_barcodes.unknown_unit')];

                continue;
            }

            $factor = $unit?->factor ?? '1';
            $baseQty = bcmul($qty, $factor, 8);
            $baseCost = bcdiv((string) $unitCostCents, $factor, 0);
            if (bccomp($baseQty, bcadd($baseQty, '0', 4), 8) !== 0 || bccomp($baseQty, '9999999999.9999', 8) > 0
                || bccomp(bcmul($baseCost, $factor, 4), (string) $unitCostCents, 4) !== 0
                || bccomp(bcmul($baseQty, $baseCost, 4), (string) (PHP_INT_MAX - $totalValueCents), 4) > 0) {
                $errors[] = ['row' => $rowNum, 'message' => __('inventory_barcodes.precision')];

                continue;
            }
            try {
                $warehouse = $warehouses[$row['warehouse_code']] ??= OpeningStock::warehouse($ctx->company, code: $row['warehouse_code']);
            } catch (ValidationException $e) {
                $errors[] = ['row' => $rowNum, 'message' => $e->getMessage()];

                continue;
            }

            $qty = bcadd($baseQty, '0', 4);
            $unitCostCents = (int) $baseCost;
            $value = (int) bcadd(bcmul($qty, $baseCost, 4), '0.5', 0);
            $accepted[] = ['item' => $item, 'warehouse_id' => $warehouse->id, 'qty' => $qty, 'unit_cost_cents' => $unitCostCents];

            $preview[] = [
                'row' => $rowNum,
                'name' => "{$item->name} · {$warehouse->code} · {$qty} {$item->baseUnitName()} × ".CsvParser::centsLabel($unitCostCents),
                'warehouse_code' => $warehouse->code,
                'sku' => $item->sku,
                'item' => $item->name,
                'unit' => $item->baseUnitName(),
                'qty' => $qty,
                'unit_cost' => CsvParser::centsLabel($unitCostCents),
                'value' => CsvParser::centsLabel($value),
                'action' => 'create',
            ];

            $totalValueCents += $value;
        }

        if ($dryRun || $errors !== [] || $accepted === []) {
            return new ImportResult(
                isDryRun: $dryRun,
                previewRows: $preview,
                errors: $errors,
                createdIds: $createdIds,
                summary: [
                    'rows' => count($rows),
                    'accepted' => count($accepted),
                    'total_value_cents' => $totalValueCents,
                ],
            );
        }

        try {
            DB::transaction(function () use ($accepted, $ctx, &$createdIds): void {
                $adjustment = StockAdjustment::withoutGlobalScopes()->create([
                    'company_id' => $ctx->company->id,
                    'adjustment_no' => $this->stockPoster->nextAdjustmentNumber($ctx->company),
                    'adjustment_date' => $ctx->conversionDate,
                    'reason' => StockAdjustmentReason::OpeningBalance,
                    'notes' => 'Opening inventory balance — carried over from QuickBooks',
                ]);

                foreach ($accepted as $i => $row) {
                    $adjustment->lines()->create([
                        'item_id' => $row['item']->id,
                        'warehouse_id' => $row['warehouse_id'],
                        'qty_change' => $row['qty'],
                        'unit_cost_cents' => $row['unit_cost_cents'],
                        'line_order' => $i,
                    ]);
                }

                $this->stockPoster->post($adjustment->fresh());
                $createdIds[] = $adjustment->id;
            });
        } catch (Throwable $e) {
            $errors[] = ['row' => 0, 'message' => 'Import aborted: '.$e->getMessage()];
        }

        return new ImportResult(
            isDryRun: $dryRun,
            previewRows: $preview,
            errors: $errors,
            createdIds: $createdIds,
            summary: [
                'rows' => count($rows),
                'created' => $errors === [] ? count($accepted) : 0,
                'accepted' => count($accepted),
                'total_value_cents' => $totalValueCents,
            ],
        );
    }
}
