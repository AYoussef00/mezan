<?php

namespace App\Services\Printing;

use App\Enums\BillType;
use App\Enums\Section;
use App\Models\Bill;
use App\Models\Company;
use App\Models\ItemBarcode;
use App\Services\Inventory\WarehouseAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use TCPDF;

final class BarcodeLabels
{
    public const LIMIT = 500;

    public function bills(Company $company): Builder
    {
        abort_unless($company->sectionEnabled(Section::Vendors)
            && auth()->user()?->canAccessSection($company, Section::Vendors), 403);

        $sites = WarehouseAccess::visible($company)->pluck('id');

        return Bill::where('company_id', $company->id)->where('bill_type', BillType::Vendor)
            ->whereNotNull('posted_at')->whereNull('voided_at')
            ->whereHas('lines', fn ($q) => $q->whereNotNull('item_id'))
            ->whereDoesntHave('lines', fn ($q) => $q->whereNotNull('warehouse_id')->whereNotIn('warehouse_id', $sites))
            ->latest('bill_date');
    }

    public function forItem(Company $company, int $barcodeId, int $copies, string $format): string
    {
        $barcode = ItemBarcode::with(['item', 'unit'])->where('company_id', $company->id)
            ->where('is_active', true)->whereHas('item', fn ($q) => $q->where('company_id', $company->id)->where('is_active', true))
            ->findOrFail($barcodeId);
        if ($copies < 1 || $copies > self::LIMIT) {
            throw ValidationException::withMessages(['copies' => __('inventory_barcodes.limit')]);
        }

        return $this->render(array_fill(0, $copies, $barcode), $format);
    }

    public function forBill(Company $company, int $billId, string $format): string
    {
        $bill = $this->bills($company)->with('lines.item.barcodes.unit')->findOrFail($billId);
        $labels = [];
        foreach ($bill->lines as $line) {
            if (! $line->item_id || $line->quantity <= 0) {
                continue;
            }
            $item = $line->item;
            $barcode = $item?->barcodes->first(fn ($b) => $b->is_active && $b->unit->is_base);
            if (! $barcode || ! $item->is_active || $item->company_id !== $company->id
                || bccomp($line->quantity, (string) (int) $line->quantity, 4) !== 0) {
                throw ValidationException::withMessages(['billId' => __('inventory_barcodes.bill_invalid')]);
            }
            if (count($labels) + (int) $line->quantity > self::LIMIT) {
                throw ValidationException::withMessages(['billId' => __('inventory_barcodes.limit')]);
            }
            $barcode->setRelation('item', $item);
            array_push($labels, ...array_fill(0, (int) $line->quantity, $barcode));
        }
        if (! $labels) {
            throw ValidationException::withMessages(['billId' => __('inventory_barcodes.bill_invalid')]);
        }

        return $this->render($labels, $format);
    }

    /** @param list<ItemBarcode> $labels */
    private function render(array $labels, string $format): string
    {
        $thermal = $format === 'thermal';
        $pdf = new class($thermal ? 'L' : 'P', 'mm', $thermal ? [58, 32] : 'A4', true, 'UTF-8') extends TCPDF
        {
            public function disableLink(): void
            {
                $this->tcpdflink = false;
            }
        };
        $pdf->disableLink();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        foreach ($labels as $index => $label) {
            $slot = $thermal ? 0 : $index % 24;
            if ($slot === 0) {
                $pdf->AddPage();
            }
            $width = $thermal ? 58 : 66;
            $x = $thermal ? 0 : 6 + ($slot % 3) * $width;
            $y = $thermal ? 0 : 10.5 + intdiv($slot, 3) * 35;
            $pdf->SetFont('dejavusans', 'B', 9);
            $pdf->SetXY($x + 2, $y + 1);
            $pdf->Cell($width - 4, 5, $label->item->name, 0, 0, 'C', false, '', 1);
            $pdf->SetFont('dejavusans', '', 8);
            $pdf->SetXY($x + 2, $y + 6);
            $pdf->Cell($width - 4, 4, $label->unit->name.'  ·  × '.rtrim(rtrim($label->unit->factor, '0'), '.'), 0, 0, 'C', false, '', 1);
            $type = $label->type === 'gtin'
                ? match (strlen($label->code)) {
                    8 => 'EAN8',
                    12 => 'UPCA',
                    13 => 'EAN13',
                    default => 'C128',
                } : 'C128';
            $pdf->write1DBarcode($label->code, $type, $x + 1, $y + 11, $width - 2, 13, 0.33, [
                'stretch' => true, 'hpadding' => 'auto', 'vpadding' => 0, 'text' => false,
            ]);
            $pdf->SetFont('dejavusansmono', '', 9);
            $pdf->SetXY($x + 2, $y + 24);
            $pdf->Cell($width - 4, 6, $label->code, 0, 0, 'C', false, '', 1);
        }

        return $pdf->Output('labels.pdf', 'S');
    }
}
