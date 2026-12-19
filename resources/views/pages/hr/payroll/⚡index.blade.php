<?php

use App\Hr\Actions\SavePayRun;
use App\Hr\Concerns\EnsuresHrPayrollEnabled;
use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRun;
use App\Models\Company;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('HR payroll')] class extends Component {
    use EnsuresHrPayrollEnabled;
    use WithPagination;

    public Company $company;

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $payDate = '';

    public string $notes = '';

    public function mount(Company $company): void
    {
        $this->ensureHrPayrollEnabled($company);
        $this->company = $company;
        $start = now()->startOfMonth();
        $this->periodStart = $start->toDateString();
        $this->periodEnd = $start->copy()->endOfMonth()->toDateString();
        $this->payDate = $start->copy()->endOfMonth()->toDateString();
    }

    #[Computed]
    public function payRuns()
    {
        return PayRun::query()
            ->withCount('lines')
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->paginate(25);
    }

    public function openCreate(): void
    {
        $start = now()->startOfMonth();
        $this->periodStart = $start->toDateString();
        $this->periodEnd = $start->copy()->endOfMonth()->toDateString();
        $this->payDate = $start->copy()->endOfMonth()->toDateString();
        $this->notes = '';
        Flux::modal('hr-pay-run-form')->show();
    }

    public function save(SavePayRun $save): void
    {
        $this->validate([
            'periodStart' => ['required', 'date'],
            'periodEnd' => ['required', 'date', 'after_or_equal:periodStart'],
            'payDate' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $payRun = $save->handle([
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'pay_date' => $this->payDate,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ]);

        Flux::modal('hr-pay-run-form')->close();
        unset($this->payRuns);

        $this->redirect(route('hr.payroll.show', [$this->company, $payRun]), navigate: true);
    }
}; ?>

<section class="w-full space-y-6" data-test="hr-payroll-index">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Payroll runs') }}</flux:heading>
            <flux:text class="text-muted-foreground">{{ __('Monthly salary runs from active HR contracts.') }}</flux:text>
        </div>
        <flux:button wire:click="openCreate" icon="plus" variant="primary" data-test="hr-pay-run-create">{{ __('New pay run') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-2">{{ __('Period') }}</th>
                    <th class="px-4 py-2">{{ __('Pay date') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                    <th class="px-4 py-2">{{ __('Lines') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->payRuns as $run)
                    <tr class="border-t border-border" wire:key="hr-pay-run-{{ $run->id }}" data-test="hr-pay-run-row">
                        <td class="px-4 py-2 tabular-nums">
                            {{ \App\Support\Locales::formatDate($run->period_start, $company->jurisdiction->shortDateFormat()) }}
                            –
                            {{ \App\Support\Locales::formatDate($run->period_end, $company->jurisdiction->shortDateFormat()) }}
                        </td>
                        <td class="px-4 py-2 tabular-nums">{{ \App\Support\Locales::formatDate($run->pay_date, $company->jurisdiction->shortDateFormat()) }}</td>
                        <td class="px-4 py-2">
                            <flux:badge size="sm" :color="$run->status === PayRunStatus::Finalized ? 'green' : ($run->status === PayRunStatus::Calculated ? 'blue' : 'zinc')">
                                {{ $run->status->label() }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-2 tabular-nums">{{ $run->lines_count }}</td>
                        <td class="px-4 py-2 text-right">
                            <flux:button size="sm" :href="route('hr.payroll.show', [$company, $run])" wire:navigate>{{ __('Open') }}</flux:button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ __('No pay runs yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->payRuns->links() }}

    <flux:modal name="hr-pay-run-form" class="max-w-lg">
        <form wire:submit="save" class="space-y-4" data-test="hr-pay-run-form">
            <flux:heading size="lg">{{ __('New pay run') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input type="date" wire:model="periodStart" :label="__('Period start')" required />
                <flux:input type="date" wire:model="periodEnd" :label="__('Period end')" required />
            </div>
            <flux:input type="date" wire:model="payDate" :label="__('Pay date')" required />
            <flux:textarea wire:model="notes" :label="__('Notes')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="$dispatch('modal-close', { name: 'hr-pay-run-form' })">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="hr-pay-run-save">{{ __('Create') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
