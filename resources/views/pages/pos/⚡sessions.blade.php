<?php

use App\Enums\SalesReceiptStatus;
use App\Models\Company;
use App\Models\PosRegister;
use App\Models\PosSession;
use App\Models\SalesReceipt;
use App\Services\Pos\PosAccess;
use App\Services\Pos\PosSessions;
use App\Services\Pos\PosSync;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Shifts')] class extends Component {
    use WithPagination;

    public Company $company;

    #[Url(as: 'register')]
    public ?int $registerId = null;

    public ?int $reportId = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->authorizePage();
    }

    public function hydrate(): void
    {
        $this->authorizePage();
    }

    private function authorizePage(): void
    {
        abort_unless(PosAccess::sells(auth()->user(), $this->company) && PosAccess::manages(auth()->user(), $this->company), 403);
        abort_if(app()->bound('current_company') && ! app('current_company')->is($this->company), 403);
    }

    public function updatedRegisterId(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function registers(): Collection
    {
        return PosRegister::query()->where('company_id', $this->company->id)->orderBy('code')->get()->keyBy('id');
    }

    #[Computed]
    public function sessions()
    {
        return PosSession::query()->where('company_id', $this->company->id)
            ->when($this->registerId, fn ($q) => $q->where('pos_register_id', $this->registerId))
            ->with(['register', 'openedBy', 'closedBy'])
            ->withSum(['receipts as sales_cents' => fn ($q) => $q->where('status', SalesReceiptStatus::Posted->value)->where('kind', SalesReceipt::KIND_SALE)], 'total_cents')
            ->withSum(['receipts as refunds_cents' => fn ($q) => $q->where('status', SalesReceiptStatus::Posted->value)->where('kind', SalesReceipt::KIND_REFUND)], 'total_cents')
            ->latest('opened_at')->latest('id')->paginate(25);
    }

    /** Sold and printed at the register, but not in the books yet. */
    #[Computed]
    public function pending(): Collection
    {
        return SalesReceipt::query()->where('company_id', $this->company->id)
            ->whereNotNull('pos_register_id')->where('status', SalesReceiptStatus::Draft->value)
            ->when($this->registerId, fn ($q) => $q->where('pos_register_id', $this->registerId))
            ->with('register')->orderBy('issued_at')->limit(100)->get();
    }

    #[Computed]
    public function report(): ?array
    {
        $session = $this->reportId
            ? PosSession::query()->where('company_id', $this->company->id)->with('register')->find($this->reportId)
            : null;

        return $session ? PosSessions::report($session) + ['register' => $session->register] : null;
    }

    public function showReport(int $id): void
    {
        $this->reportId = $id;
        unset($this->report);
        Flux::modal('session-report')->show();
    }

    public function retry(int $id, PosSync $sync): void
    {
        $receipt = SalesReceipt::query()->where('company_id', $this->company->id)->whereNotNull('pos_register_id')->findOrFail($id);
        $receipt = $sync->retry($receipt);
        unset($this->pending, $this->sessions);

        if ($receipt->status === SalesReceiptStatus::Posted) {
            Flux::toast(variant: 'success', text: __('pos.admin.saved'));
        } else {
            Flux::toast(variant: 'danger', text: $receipt->pos_sync_error ?: __('pos.ui.refused'));
        }
    }

    public function money(?int $cents): string
    {
        return number_format(($cents ?? 0) / 100, 2);
    }

    /** @return list<array{0: string, 1: string}> */
    public function reportRows(array $report): array
    {
        $rows = [
            [__('pos.ui.sales_count'), (string) $report['sales_count']],
            [__('pos.ui.gross_sales'), $this->money($report['sales_cents'])],
            [__('pos.ui.refunds_label'), $report['refunds_count'].' · '.$this->money($report['refunds_cents'])],
            [__('pos.ui.net_sales'), $this->money($report['net_cents'])],
            [__('pos.ui.vat'), $this->money($report['tax_cents'])],
        ];
        foreach ($report['tenders'] as $kind => $cents) {
            $rows[] = [__('pos.admin.kinds.'.$kind), $this->money($cents)];
        }
        $rows[] = [__('pos.ui.opening_float'), $this->money($report['session']['opening_float_cents'])];
        $rows[] = [__('pos.ui.cash_in'), $this->money($report['cash_in_cents'])];
        $rows[] = [__('pos.ui.cash_out'), $this->money($report['cash_out_cents'])];
        $rows[] = [__('pos.ui.expected_cash'), $this->money($report['expected_cash_cents'])];
        if ($report['counted_cash_cents'] !== null) {
            $rows[] = [__('pos.ui.counted_cash'), $this->money($report['counted_cash_cents'])];
            $rows[] = [__('pos.admin.difference'), $this->money($report['difference_cents'])];
        }

        return $rows;
    }
}; ?>

<section class="w-full space-y-8">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('pos.admin.sessions_title') }}</flux:heading>
            <flux:text>{{ __('pos.admin.sessions_intro') }}</flux:text>
        </div>
        <flux:select wire:model.live="registerId" class="sm:max-w-56" :aria-label="__('pos.admin.register')">
            <option value="">{{ __('pos.admin.all_registers') }}</option>
            @foreach ($this->registers as $register)
                <option value="{{ $register->id }}">{{ $register->code }} · {{ $register->name }}</option>
            @endforeach
        </flux:select>
    </div>

    <div class="space-y-3">
        <div>
            <flux:heading size="lg" level="2">{{ __('pos.admin.pending_title') }}</flux:heading>
            <flux:text>{{ __('pos.admin.pending_intro') }}</flux:text>
        </div>
        <ul class="divide-y divide-border rounded-lg border border-border">
            @forelse ($this->pending as $receipt)
                <li wire:key="pending-{{ $receipt->id }}" class="flex flex-col gap-2 p-4 sm:flex-row sm:items-center">
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <bdi class="font-mono text-sm">{{ $receipt->sales_receipt_no }}</bdi>
                            @if ($receipt->isRefund())
                                <flux:badge color="amber" size="sm">{{ __('pos.ui.refund') }}</flux:badge>
                            @endif
                            <span class="font-mono font-semibold">{{ $this->money($receipt->total_cents) }}</span>
                            <span class="text-sm text-muted-foreground">{{ $receipt->issued_at?->format('Y-m-d H:i') }}</span>
                        </div>
                        @if ($receipt->pos_sync_error)
                            <flux:text class="break-words text-red-600 dark:text-red-400">{{ $receipt->pos_sync_error }}</flux:text>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        <flux:button size="sm" variant="ghost" :href="route('sales-receipts.show', [$company, $receipt])" wire:navigate>{{ __('pos.admin.view_receipt') }}</flux:button>
                        <flux:button size="sm" variant="primary" icon="arrow-path" wire:click="retry({{ $receipt->id }})">{{ __('pos.admin.retry') }}</flux:button>
                    </div>
                </li>
            @empty
                <li class="p-6 text-center text-sm text-muted-foreground">{{ __('pos.admin.no_pending') }}</li>
            @endforelse
        </ul>
    </div>

    <div class="space-y-3">
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-start">
                    <tr>
                        <th class="px-4 py-2 text-start font-medium">{{ __('pos.admin.register') }}</th>
                        <th class="px-4 py-2 text-start font-medium">{{ __('pos.admin.cashier') }}</th>
                        <th class="px-4 py-2 text-start font-medium">{{ __('pos.admin.opened') }}</th>
                        <th class="px-4 py-2 text-start font-medium">{{ __('pos.admin.closed') }}</th>
                        <th class="px-4 py-2 text-end font-medium">{{ __('pos.admin.net_sales') }}</th>
                        <th class="px-4 py-2 text-end font-medium">{{ __('pos.admin.difference') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->sessions as $session)
                        <tr wire:key="session-{{ $session->id }}">
                            <td class="px-4 py-2"><bdi class="font-mono">{{ $session->register?->code }}</bdi> {{ $session->register?->name }}</td>
                            <td class="px-4 py-2">{{ $session->openedBy?->name }}</td>
                            <td class="px-4 py-2 whitespace-nowrap">{{ $session->opened_at?->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-2 whitespace-nowrap">
                                @if ($session->isOpen())
                                    <flux:badge color="blue" size="sm">{{ __('pos.session_status.open') }}</flux:badge>
                                @else
                                    {{ $session->closed_at?->format('Y-m-d H:i') }}
                                @endif
                            </td>
                            <td class="px-4 py-2 text-end font-mono">{{ $this->money((int) $session->sales_cents - (int) $session->refunds_cents) }}</td>
                            <td @class(['px-4 py-2 text-end font-mono', 'text-red-600 dark:text-red-400' => $session->difference_cents < 0, 'text-green-600 dark:text-green-400' => $session->difference_cents > 0])>
                                {{ $session->isOpen() ? '—' : $this->money($session->difference_cents) }}
                            </td>
                            <td class="px-4 py-2 text-end">
                                <flux:button size="sm" variant="ghost" wire:click="showReport({{ $session->id }})">{{ __('pos.admin.report') }}</flux:button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-center text-muted-foreground">{{ __('pos.admin.no_sessions') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->sessions->links() }}
    </div>

    <flux:modal name="session-report" class="w-full max-w-md">
        @if ($report = $this->report)
            <div class="space-y-4">
                <flux:heading size="lg">{{ $report['session']['status'] === 'open' ? __('pos.ui.x_report') : __('pos.ui.z_report') }} · {{ $report['register']->code }}</flux:heading>
                <dl class="divide-y divide-border text-sm">
                    @foreach ($this->reportRows($report) as [$label, $value])
                        <div class="flex justify-between gap-4 py-1.5">
                            <dt>{{ $label }}</dt>
                            <dd class="font-mono">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if ($report['pending_count'])
                    <flux:callout variant="warning" icon="exclamation-triangle">{{ __('pos.errors.close_pending', ['count' => $report['pending_count']]) }}</flux:callout>
                @endif
                <div class="flex justify-end">
                    <flux:modal.close><flux:button variant="filled">{{ __('pos.ui.close') }}</flux:button></flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
