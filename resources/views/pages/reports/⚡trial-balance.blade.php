<?php

use App\Concerns\EmailsReport;
use App\Concerns\HasCustomReportHeader;
use App\Concerns\HasReportDateRange;
use App\Concerns\HasReportNumberFormat;
use App\Concerns\Memorizable;
use App\Enums\NormalBalance;
use App\Models\Company;
use App\Services\Reporting\CsvExporter;
use App\Services\Reporting\PdfExporter;
use App\Services\Reporting\ReportCalculator;
use App\Services\Reporting\XlsxExporter;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Trial Balance')] class extends Component {
    use EmailsReport;
    use HasCustomReportHeader;
    use HasReportDateRange;
    use HasReportNumberFormat;
    use Memorizable;

    public Company $company;

    /** Legacy query param from as-of links (`?as_of=`). Mapped onto the date range in mount(). */
    #[Url(as: 'as_of')]
    public string $asOf = '';

    #[Url(as: 'type')]
    public string $accountType = '';

    public function mount(Company $company): void
    {
        $this->company = $company;

        $urlHasRange = request()->filled('start') || request()->filled('end');
        $urlAsOf = (string) request('as_of', '');

        if ($this->endDate !== '' && $this->startDate === '') {
            $this->applyAsOfDateRange($this->endDate);
        } elseif ($this->startDate !== '' && $this->endDate === '') {
            $this->endDate = $this->company->currentDateTime()->toDateString();
            $this->preset = 'custom';
        } else {
            $this->initReportDateRange();
        }

        if ($urlAsOf !== '' && ! $urlHasRange) {
            $this->applyAsOfDateRange($urlAsOf);
        }

        $this->applyMemorized((int) request('memorized'));
        $this->asOf = '';
    }

    protected function reportKey(): string
    {
        return 'reports.trial-balance';
    }

    private function applyAsOfDateRange(string $asOf): void
    {
        $date = CarbonImmutable::parse($asOf);
        $this->endDate = $date->toDateString();
        $this->startDate = app(ReportCalculator::class)
            ->fiscalYearStart($this->company, $date)
            ->toDateString();
        $this->preset = 'custom';
    }

    /**
     * @return array{0: int, 1: int} debit, credit
     */
    private function debitCreditColumns(NormalBalance $normalBalance, int $balance): array
    {
        if ($normalBalance === NormalBalance::Debit) {
            return [$balance > 0 ? $balance : 0, $balance < 0 ? -$balance : 0];
        }

        return [$balance < 0 ? -$balance : 0, $balance > 0 ? $balance : 0];
    }

    /**
     * @return array{rows: array<int, array{id: int, code: string, name: string, type: string, opening_debit: int, opening_credit: int, period_debit: int, period_credit: int, debit: int, credit: int}>, totals: array{opening_debit: int, opening_credit: int, period_debit: int, period_credit: int, debit: int, credit: int}}
     */
    #[Computed]
    public function report(): array
    {
        if ($this->asOf !== '') {
            $this->applyAsOfDateRange($this->asOf);
        }

        $start = CarbonImmutable::parse($this->startDate);
        $end = CarbonImmutable::parse($this->endDate);
        $tb = app(ReportCalculator::class)->trialBalancePeriod($this->company, $start, $end);

        $rows = [];
        $totals = [
            'opening_debit' => 0,
            'opening_credit' => 0,
            'period_debit' => 0,
            'period_credit' => 0,
            'debit' => 0,
            'credit' => 0,
        ];

        foreach ($tb as $row) {
            $account = $row['account'];

            if ($this->accountType !== '' && $account->type->value !== $this->accountType) {
                continue;
            }

            [$openingDebit, $openingCredit] = $this->debitCreditColumns($account->normal_balance, $row['opening']);
            [$closingDebit, $closingCredit] = $this->debitCreditColumns($account->normal_balance, $row['closing']);

            $rows[] = [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->displayName(),
                'type' => $account->type->label(),
                'opening_debit' => $openingDebit,
                'opening_credit' => $openingCredit,
                'period_debit' => $row['period_debit'],
                'period_credit' => $row['period_credit'],
                'debit' => $closingDebit,
                'credit' => $closingCredit,
            ];

            $totals['opening_debit'] += $openingDebit;
            $totals['opening_credit'] += $openingCredit;
            $totals['period_debit'] += $row['period_debit'];
            $totals['period_credit'] += $row['period_credit'];
            $totals['debit'] += $closingDebit;
            $totals['credit'] += $closingCredit;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    public function exportCsv()
    {
        $r = $this->report;

        return app(CsvExporter::class)->stream(
            'trial-balance-'.$this->startDate.'-'.$this->endDate.'.csv',
            ['Code', 'Account', 'Type', 'Opening debit', 'Opening credit', 'Period debit', 'Period credit', 'Closing debit', 'Closing credit'],
            collect($r['rows'])->map(fn ($row) => [
                $row['code'], $row['name'], $row['type'],
                CsvExporter::cents($row['opening_debit']),
                CsvExporter::cents($row['opening_credit']),
                CsvExporter::cents($row['period_debit']),
                CsvExporter::cents($row['period_credit']),
                CsvExporter::cents($row['debit']),
                CsvExporter::cents($row['credit']),
            ])->push([
                '', 'TOTAL', '',
                CsvExporter::cents($r['totals']['opening_debit']),
                CsvExporter::cents($r['totals']['opening_credit']),
                CsvExporter::cents($r['totals']['period_debit']),
                CsvExporter::cents($r['totals']['period_credit']),
                CsvExporter::cents($r['totals']['debit']),
                CsvExporter::cents($r['totals']['credit']),
            ]),
        );
    }

    public function exportXlsx()
    {
        return app(XlsxExporter::class)->trialBalance(
            "trial-balance-{$this->startDate}-{$this->endDate}.xlsx",
            $this->company,
            $this->report,
            $this->endDate,
            $this->numberFormat->xlsxMoneyFormat(),
            $this->startDate,
        );
    }

    public function exportPdf()
    {
        return app(PdfExporter::class)->download('pdf.reports.trial-balance', [
            'company' => $this->company,
            'report' => $this->report,
            'start' => $this->startDate,
            'asOf' => $this->endDate,
            'title' => $this->effectiveTitle('Trial Balance'),
            'fmt' => $this->numberFormat,
        ], "trial-balance-{$this->startDate}-{$this->endDate}.pdf");
    }
}; ?>

<section class="w-full">
    <x-reports.control-bar
        :title="$this->effectiveTitle(__('Trial Balance'))"
        :subtitle="$company->name.' · '.\App\Support\Locales::displayDate($startDate).' '.__('to').' '.\App\Support\Locales::displayDate($endDate).($this->numberFormat->unitsSuffix() ?? '')"
        mode="range"
        :number-format="true"
        :title-editable="true"
        :memorizable="true"
        :emailable="$this->canEmailReport()"
        :print-url="$this->printReportUrl()"
        :start-label="__('From')"
        :end-label="__('To')"
    >
        <flux:select wire:model.live="accountType" :label="__('Type')" class="max-w-[180px]" data-test="filter-account-type">
            <flux:select.option value="">{{ __('All types') }}</flux:select.option>
            @foreach (\App\Enums\AccountType::cases() as $type)
                <flux:select.option value="{{ $type->value }}">{{ __($type->label()) }}</flux:select.option>
            @endforeach
        </flux:select>
    </x-reports.control-bar>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left" rowspan="2">{{ __('Code') }}</th>
                    <th class="px-4 py-2 text-left" rowspan="2">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-left" rowspan="2">{{ __('Type') }}</th>
                    <th class="px-4 py-2 text-center" colspan="2">{{ __('Opening') }}</th>
                    <th class="px-4 py-2 text-center" colspan="2">{{ __('Period') }}</th>
                    <th class="px-4 py-2 text-center" colspan="2">{{ __('Closing') }}</th>
                </tr>
                <tr>
                    <th class="px-4 py-2 text-right">{{ __('Debit') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Credit') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Debit') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Credit') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Debit') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Credit') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @php $fmt = $this->numberFormat; @endphp
                @forelse ($this->report['rows'] as $row)
                    @php
                        $drillUrl = route('reports.general-ledger', [
                            'company' => $company->slug,
                            'account' => $row['id'],
                            'start' => $startDate,
                            'end' => $endDate,
                        ]);
                    @endphp
                    <tr data-test="tb-row">
                        <td class="px-4 py-2 font-mono">
                            <a href="{{ $drillUrl }}" class="underline" data-test="tb-account-link">{{ $row['code'] }}</a>
                        </td>
                        <td class="px-4 py-2">
                            <a href="{{ $drillUrl }}" class="underline">{{ $row['name'] }}</a>
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $row['type'] }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['opening_debit'] ? $fmt->format($row['opening_debit']) : '' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['opening_credit'] ? $fmt->format($row['opening_credit']) : '' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['period_debit'] ? $fmt->format($row['period_debit']) : '' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['period_credit'] ? $fmt->format($row['period_credit']) : '' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['debit'] ? $fmt->format($row['debit']) : '' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $row['credit'] ? $fmt->format($row['credit']) : '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ __('No activity in this period.') }}</td></tr>
                @endforelse
            </tbody>
            <tfoot class="bg-muted">
                <tr class="text-base">
                    <td colspan="3" class="px-4 py-2 text-right font-semibold">{{ __('Totals') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-opening-dr">{{ $this->numberFormat->format($this->report['totals']['opening_debit']) }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-opening-cr">{{ $this->numberFormat->format($this->report['totals']['opening_credit']) }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-period-dr">{{ $this->numberFormat->format($this->report['totals']['period_debit']) }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-period-cr">{{ $this->numberFormat->format($this->report['totals']['period_credit']) }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-dr">{{ $this->numberFormat->format($this->report['totals']['debit']) }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="tb-total-cr">{{ $this->numberFormat->format($this->report['totals']['credit']) }}</td>
                </tr>
                @if ($accountType === '' && (
                    $this->report['totals']['opening_debit'] !== $this->report['totals']['opening_credit']
                    || $this->report['totals']['period_debit'] !== $this->report['totals']['period_credit']
                    || $this->report['totals']['debit'] !== $this->report['totals']['credit']
                ))
                    <tr><td colspan="9" class="px-4 py-2 text-right text-red-600">{{ __('Trial balance is out of balance — this should never happen!') }}</td></tr>
                @endif
            </tfoot>
        </table>
    </div>
</section>
