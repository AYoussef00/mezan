<?php

namespace App\Services\Reporting;

use App\Models\Company;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shared URL, pagination and export behaviour for the three stock views. */
trait HasInventorySnapshot
{
    use WithPagination;

    public Company $company;

    #[Url(as: 'warehouse')]
    public ?int $warehouseId = null;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'low')]
    public bool $lowStockOnly = false;

    #[Url]
    public string $threshold = '';

    #[Url(as: 'as_of')]
    public string $asOf = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['warehouseId', 'search', 'lowStockOnly', 'threshold', 'asOf'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('warehouseId', 'search', 'lowStockOnly', 'threshold', 'asOf');
        $this->resetPage();
    }

    protected function valuation(): bool
    {
        return false;
    }

    #[Computed]
    public function report(): array
    {
        return $this->snapshot(25);
    }

    private function snapshot(?int $perPage): array
    {
        $threshold = ! $this->valuation() && preg_match('/^\d{1,10}(\.\d{1,4})?$/D', $this->threshold)
            ? (float) $this->threshold : null;

        return app(InventoryReportBuilder::class)->snapshot(
            $this->company, $this->warehouseId, $this->asOf ?: null, $this->search,
            ! $this->valuation() && $this->lowStockOnly, $threshold, $perPage, $this->valuation(),
        );
    }

    public function exportCsv(): StreamedResponse
    {
        $report = $this->snapshot(null);
        $cost = $report['can_cost'];
        $valuation = $this->valuation();
        $columns = ['as_of', 'warehouse', 'sku', 'item', 'on_hand'];
        if (! $valuation) {
            if (! $this->asOf) {
                array_push($columns, 'reserved', 'available');
            }
            array_push($columns, 'reorder', 'low');
        }
        if ($cost) {
            array_push($columns, 'unit_cost', 'value');
        }
        $rows = $report['rows']->map(function (array $row) use ($cost, $valuation) {
            $cells = [$this->asOf ?: __('inventory_reports.current'), $row['warehouse'], $row['sku'], $row['name'], $row['qty']];
            if (! $valuation) {
                if (! $this->asOf) {
                    array_push($cells, $row['reserved'], $row['available']);
                }
                array_push($cells, $row['reorder_point'], $row['below_reorder'] ? __('inventory_reports.low') : '');
            }
            if ($cost) {
                array_push($cells, CsvExporter::cents($row['unit_cost_cents']), CsvExporter::cents($row['value_cents']));
            }

            return $cells;
        });

        if ($valuation && $cost) {
            $rows->push(['', '', '', __('inventory_reports.physical'), '', '', CsvExporter::cents($report['physical_value_cents'])]);
        }
        if ($report['transit']->isNotEmpty()) {
            $rows->push([], [__('inventory_reports.transit')]);
            $headers = ['transfer', 'shipped', 'from_site', 'to_site', 'sku', 'item', 'quantity'];
            if ($cost) {
                $headers[] = 'value';
            }
            $rows->push(array_map(fn ($key) => __('inventory_reports.'.$key), $headers));
            foreach ($report['transit'] as $shipment) {
                $line = [$shipment['transfer_no'], $shipment['shipped_on'], $shipment['from'], $shipment['to'],
                    $shipment['sku'], $shipment['name'], $shipment['qty']];
                if ($cost) {
                    $line[] = $shipment['value_cents'] === null ? '' : CsvExporter::cents($shipment['value_cents']);
                }
                $rows->push($line);
            }
        }
        if ($valuation && $cost) {
            $rows->push([]);
            foreach (['total_value' => 'total', 'ledger' => 'ledger', 'difference' => 'difference'] as $field => $label) {
                if ($report[$field.'_cents'] !== null) {
                    $rows->push([__('inventory_reports.'.$label), CsvExporter::cents($report[$field.'_cents'])]);
                }
            }
        }

        return app(CsvExporter::class)->stream(
            $valuation ? 'inventory-valuation.csv' : 'inventory-stock-status.csv',
            array_map(fn ($key) => __('inventory_reports.'.$key), $columns), $rows,
        );
    }
}
