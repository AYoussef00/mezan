<?php

use App\Hr\Actions\CalculatePayRun;
use App\Hr\Actions\FinalizePayRun;
use App\Hr\Actions\SavePayRun;
use App\Hr\Concerns\EnsuresHrPayrollEnabled;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('HR pay run')] class extends Component {
    use EnsuresHrPayrollEnabled;

    public Company $company;

    public PayRun $payRun;

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $payDate = '';

    public string $notes = '';

    public function mount(Company $company, PayRun $hrPayRun): void
    {
        $this->ensureHrPayrollEnabled($company);
        abort_unless($hrPayRun->company_id === $company->id, 404);

        $this->company = $company;
        $this->payRun = $hrPayRun->load(['lines.employeeProfile.contact']);
        $this->syncFormFromPayRun();
    }

    #[Computed]
    public function totals(): array
    {
        $lines = $this->payRun->lines;

        return [
            'gross' => (int) $lines->sum('gross_cents'),
            'net' => (int) $lines->sum('net_cents'),
            'count' => $lines->count(),
        ];
    }

    public function saveDetails(SavePayRun $save): void
    {
        abort_unless($this->payRun->status->isEditable(), 403);

        $this->validate([
            'periodStart' => ['required', 'date'],
            'periodEnd' => ['required', 'date', 'after_or_equal:periodStart'],
            'payDate' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $this->payRun = $save->handle([
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'pay_date' => $this->payDate,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ], $this->payRun)->load(['lines.employeeProfile.contact']);

        $this->syncFormFromPayRun();
        unset($this->totals);
        Flux::toast(variant: 'success', text: __('Pay run updated.'));
    }

    public function calculate(CalculatePayRun $calculate): void
    {
        $this->payRun = $calculate->handle($this->payRun)->load(['lines.employeeProfile.contact']);
        $this->syncFormFromPayRun();
        unset($this->totals);
        Flux::toast(variant: 'success', text: __('Pay run calculated.'));
    }

    public function finalize(FinalizePayRun $finalize): void
    {
        $this->payRun = $finalize->handle($this->payRun)->load(['lines.employeeProfile.contact']);
        $this->syncFormFromPayRun();
        unset($this->totals);
        Flux::toast(variant: 'success', text: __('Pay run finalized.'));
    }

    private function syncFormFromPayRun(): void
    {
        $this->periodStart = $this->payRun->period_start->toDateString();
        $this->periodEnd = $this->payRun->period_end->toDateString();
        $this->payDate = $this->payRun->pay_date->toDateString();
        $this->notes = (string) ($this->payRun->notes ?? '');
    }

    public function money(int $cents, ?string $currency = null): string
    {
        return number_format($cents / 100, 2).' '.strtoupper((string) ($currency ?: $this->company->currency_code ?: 'SAR'));
    }
}; ?>

<section class="w-full space-y-6" data-test="hr-payroll-show">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:button size="sm" :href="route('hr.payroll.index', $company)" icon="arrow-left" variant="ghost" class="mb-2" wire:navigate>
                {{ __('Back to payroll runs') }}
            </flux:button>
            <flux:heading size="xl" level="1">{{ __('Pay run') }}</flux:heading>
            <flux:text class="text-muted-foreground tabular-nums">
                {{ $payRun->period_start->toDateString() }} → {{ $payRun->period_end->toDateString() }}
            </flux:text>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <flux:badge :color="$payRun->status === PayRunStatus::Finalized ? 'green' : ($payRun->status === PayRunStatus::Calculated ? 'blue' : 'zinc')">
                {{ $payRun->status->label() }}
            </flux:badge>
            @if ($payRun->status->isEditable())
                <flux:button wire:click="calculate" variant="primary" data-test="hr-pay-run-calculate">{{ __('Calculate') }}</flux:button>
            @endif
            @if ($payRun->status === PayRunStatus::Calculated)
                <flux:button
                    wire:click="finalize"
                    wire:confirm="{{ __('Finalize this pay run? It can no longer be recalculated.') }}"
                    data-test="hr-pay-run-finalize"
                >{{ __('Finalize') }}</flux:button>
            @endif
        </div>
    </div>

    @if ($payRun->status->isEditable())
        <form wire:submit="saveDetails" class="space-y-4 rounded-lg border border-border p-5">
            <flux:heading size="sm">{{ __('Period details') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input type="date" wire:model="periodStart" :label="__('Period start')" required />
                <flux:input type="date" wire:model="periodEnd" :label="__('Period end')" required />
                <flux:input type="date" wire:model="payDate" :label="__('Pay date')" required />
            </div>
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="2" />
            <div class="flex justify-end">
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    @endif

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-lg border border-border p-4">
            <flux:text class="text-sm text-muted-foreground">{{ __('Employees') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->totals['count'] }}</div>
        </div>
        <div class="rounded-lg border border-border p-4">
            <flux:text class="text-sm text-muted-foreground">{{ __('Gross') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->money($this->totals['gross'], $company->currency_code) }}</div>
        </div>
        <div class="rounded-lg border border-border p-4">
            <flux:text class="text-sm text-muted-foreground">{{ __('Net') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->money($this->totals['net'], $company->currency_code) }}</div>
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm" data-test="hr-pay-run-lines">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Employee') }}</th>
                    <th class="px-4 py-2">{{ __('Basic salary') }}</th>
                    <th class="px-4 py-2">{{ __('Allowances') }}</th>
                    <th class="px-4 py-2">{{ __('Gross') }}</th>
                    <th class="px-4 py-2">{{ __('Net') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payRun->lines as $line)
                    @php
                        $allowances = (int) $line->housing_allowance_cents + (int) $line->transport_allowance_cents + (int) $line->other_allowance_cents;
                    @endphp
                    <tr class="border-t border-border" wire:key="hr-pay-line-{{ $line->id }}" data-test="hr-pay-run-line">
                        <td class="px-4 py-2">
                            <div class="font-medium">{{ $line->employeeProfile?->contact?->display_name }}</div>
                            <div class="text-xs text-muted-foreground">{{ $line->employeeProfile?->employee_number }}</div>
                        </td>
                        <td class="px-4 py-2 tabular-nums">{{ $this->money((int) $line->basic_cents, $line->currency) }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $this->money($allowances, $line->currency) }}</td>
                        <td class="px-4 py-2 tabular-nums">{{ $this->money((int) $line->gross_cents, $line->currency) }}</td>
                        <td class="px-4 py-2 tabular-nums font-medium">{{ $this->money((int) $line->net_cents, $line->currency) }}</td>
                        <td class="px-4 py-2 text-right">
                            @if ($payRun->status !== PayRunStatus::Draft)
                                <flux:button
                                    size="sm"
                                    :href="route('hr.payslips.print', [$company, $line])"
                                    target="_blank"
                                    data-test="hr-payslip-print"
                                >{{ __('Payslip') }}</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">
                            {{ __('No lines yet. Calculate to pull active contracts.') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
