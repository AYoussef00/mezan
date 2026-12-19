<?php

use App\Concerns\HasReportDateRange;
use App\Enums\JurisdictionCapability;
use App\Models\Company;
use App\Services\Reporting\CsvExporter;
use App\Services\Tax\SaudiVatReturnCalculator;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Saudi VAT Return')] class extends Component {
    use HasReportDateRange;

    public Company $company;

    public function mount(Company $company): void
    {
        abort_unless($company->supports(JurisdictionCapability::SaudiVatReturn), 403);

        $this->company = $company;

        if ($this->startDate === '' || $this->endDate === '') {
            $previous = $this->company->currentDateTime()->startOfQuarter()->subQuarter();
            $this->preset = 'custom';
            $this->startDate = $previous->toDateString();
            $this->endDate = $previous->endOfQuarter()->toDateString();
        }
    }

    /**
     * @return array<string, int>|null
     */
    #[Computed]
    public function figures(): ?array
    {
        try {
            $start = CarbonImmutable::parse($this->startDate);
            $end = CarbonImmutable::parse($this->endDate);
        } catch (\Throwable) {
            return null;
        }

        if ($end->lt($start)) {
            return null;
        }

        return app(SaudiVatReturnCalculator::class)->forPeriod($this->company, $start, $end);
    }

    public function updated(): void
    {
        unset($this->figures);
    }

    public function exportCsv()
    {
        $figures = $this->figures;
        if (! $figures) {
            return null;
        }

        $rows = collect($this->rows($figures))->map(fn (array $row) => [
            $row['label'],
            CsvExporter::cents($row['cents']),
        ]);

        return app(CsvExporter::class)->stream(
            "saudi-vat-return-{$this->startDate}-{$this->endDate}.csv",
            [__('Description'), __('Amount')],
            $rows,
        );
    }

    /**
     * @param  array<string, int>  $figures
     * @return list<array{label: string, cents: int}>
     */
    public function rows(array $figures): array
    {
        return [
            ['label' => __('Standard-rated sales'), 'cents' => $figures['standard_sales_cents']],
            ['label' => __('VAT on standard-rated sales'), 'cents' => $figures['standard_sales_vat_cents']],
            ['label' => __('Zero-rated sales'), 'cents' => $figures['zero_rated_sales_cents']],
            ['label' => __('Exempt sales'), 'cents' => $figures['exempt_sales_cents']],
            ['label' => __('Standard-rated purchases'), 'cents' => $figures['standard_purchases_cents']],
            ['label' => __('Recoverable input VAT'), 'cents' => $figures['input_vat_cents']],
            ['label' => __('Net VAT due'), 'cents' => $figures['net_vat_cents']],
            ['label' => __('VAT account movement'), 'cents' => $figures['vat_payable_balance_cents']],
            ['label' => __('Difference'), 'cents' => $figures['difference_cents']],
        ];
    }
}; ?>

<section class="w-full">
    <x-reports.control-bar
        :title="__('Saudi VAT Return')"
        :subtitle="__('Posted sales and purchases for the selected period, reconciled to the VAT payable account.')"
        mode="range"
        :exports="['csv']"
        :exports-disabled="$this->figures === null"
    />

    @if ($this->figures)
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm" data-test="saudi-vat-return">
                <tbody class="divide-y divide-border">
                    @foreach ($this->rows($this->figures) as $row)
                        <tr>
                            <td class="px-4 py-2">{{ $row['label'] }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($row['cents'] / 100, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
