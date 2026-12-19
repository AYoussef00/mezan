<?php

use App\Actions\Accounting\CloseAccountingPeriod;
use App\Actions\Accounting\CloseFiscalYear;
use App\Actions\Accounting\ReopenAccountingPeriod;
use App\Actions\Accounting\ReopenFiscalYear;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\AccountingPeriodClose;
use App\Models\Company;
use App\Models\FiscalYearClose;
use App\Models\JournalEntry;
use App\Services\Reporting\ReportCalculator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Close fiscal year')] class extends Component {
    public Company $company;

    public string $password = '';

    public ?string $pendingStart = null;

    public string $pendingAction = '';

    public function mount(Company $company): void
    {
        abort_unless(in_array(auth()->user()?->companyRole($company), [CompanyRole::Owner, CompanyRole::Admin], true), 403);

        $this->company = $company;
    }

    #[Computed]
    public function fiscalYearStartLabel(): string
    {
        $month = (int) ($this->company->fiscal_year_start_month ?? 1);

        return CarbonImmutable::create(null, $month, 1)->translatedFormat('F');
    }

    #[Computed]
    public function equityAccount(): ?Account
    {
        $subtype = $this->company->organization_type?->isNonProfit()
            ? AccountSubtype::UnrestrictedNetAssets
            : AccountSubtype::RetainedEarnings;

        return Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('subtype', $subtype->value)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * @return list<array{
     *     start: string,
     *     end: string,
     *     net_income: int,
     *     closed: bool,
     *     complete: bool,
     *     can_close: bool,
     *     can_reopen: bool,
     *     journal_id: int|null,
     *     closed_at: string|null,
     *     closed_by: string|null,
     *     blocker: string|null,
     *     has_drafts: bool
     * }>
     */
    #[Computed]
    public function years(): array
    {
        $calculator = app(ReportCalculator::class);
        $today = $this->company->currentDateTime()->startOfDay();

        $firstDate = JournalEntry::query()
            ->where('company_id', $this->company->id)
            ->where('is_posted', true)
            ->min('entry_date');

        if ($firstDate === null) {
            return [];
        }

        $cursor = $calculator->fiscalYearStart($this->company, CarbonImmutable::parse($firstDate));
        $rows = [];
        $oldestOpen = null;
        $latestClosed = null;

        $closes = FiscalYearClose::query()
            ->with('closedBy')
            ->where('company_id', $this->company->id)
            ->get()
            ->keyBy(fn (FiscalYearClose $close) => $close->fiscal_year_start->toDateString());

        while ($cursor->lessThanOrEqualTo($calculator->fiscalYearStart($this->company, $today))) {
            $end = $calculator->fiscalYearEnd($this->company, $cursor);
            $startKey = $cursor->toDateString();
            $close = $closes->get($startKey);
            $closed = $close?->isClosed() ?? false;
            $complete = $end->lessThan($today);

            if ($complete && ! $closed && $oldestOpen === null) {
                $oldestOpen = $startKey;
            }

            if ($closed) {
                $latestClosed = $startKey;
            }

            $rows[] = [
                'start' => $startKey,
                'end' => $end->toDateString(),
                'net_income' => $calculator->totalForType($this->company, AccountType::Income, $cursor, $end, excludeClosing: true)
                    - $calculator->totalForType($this->company, AccountType::Expense, $cursor, $end, excludeClosing: true),
                'closed' => $closed,
                'complete' => $complete,
                'can_close' => false,
                'can_reopen' => false,
                'journal_id' => $closed ? $close?->journal_entry_id : null,
                'closed_at' => $closed ? $close?->closed_at?->timezone($this->company->timezone ?: 'UTC')->toDateString() : null,
                'closed_by' => $closed ? $close?->closedBy?->name : null,
                'blocker' => $this->blockerFor($startKey, $end, $complete, $closed, $oldestOpen),
                'has_drafts' => ! $closed && $this->draftCount($startKey, $end) > 0,
            ];

            $cursor = $cursor->addYear();
        }

        foreach ($rows as $index => $row) {
            $rows[$index]['can_close'] = $row['complete']
                && ! $row['closed']
                && $row['start'] === $oldestOpen
                && $row['blocker'] === null;
            $rows[$index]['can_reopen'] = $row['closed'] && $row['start'] === $latestClosed;
        }

        return $rows;
    }

    #[Computed]
    public function pendingYear(): ?array
    {
        if ($this->pendingStart === null) {
            return null;
        }

        foreach ($this->years as $year) {
            if ($year['start'] === $this->pendingStart) {
                return $year;
            }
        }

        return null;
    }

    public function money(int $cents): string
    {
        return Money::fromCents($cents, $this->company->currency_code ?? 'CAD')->format();
    }

    public function confirm(string $start, string $action): void
    {
        $this->pendingStart = $start;
        $this->pendingAction = $action;
        $this->password = '';
        $this->resetErrorBag();
        unset($this->pendingYear);
        Flux::modal('fiscal-year-close-confirm')->show();
    }

    public function submit(): void
    {
        $this->validate([
            'password' => ['required', 'string'],
            'pendingStart' => ['required', 'date'],
            'pendingAction' => ['required', 'in:close,reopen,close-period,reopen-period'],
        ]);

        try {
            if ($this->pendingAction === 'close') {
                app(CloseFiscalYear::class)->handle($this->company, auth()->user(), (string) $this->pendingStart, $this->password);
                Flux::toast(variant: 'success', text: __('Fiscal year closed.'));
            } elseif ($this->pendingAction === 'reopen') {
                app(ReopenFiscalYear::class)->handle($this->company, auth()->user(), (string) $this->pendingStart, $this->password);
                Flux::toast(variant: 'success', text: __('Fiscal year reopened.'));
            } elseif ($this->pendingAction === 'close-period') {
                app(CloseAccountingPeriod::class)->handle($this->company, auth()->user(), (string) $this->pendingStart, $this->password);
                Flux::toast(variant: 'success', text: __('Accounting period closed.'));
            } else {
                app(ReopenAccountingPeriod::class)->handle($this->company, auth()->user(), (string) $this->pendingStart, $this->password);
                Flux::toast(variant: 'success', text: __('Accounting period reopened.'));
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field === 'password' ? 'password' : 'pendingStart', $messages[0]);
            }

            return;
        }

        $this->password = '';
        $this->pendingStart = null;
        $this->pendingAction = '';
        unset($this->years, $this->periods, $this->pendingYear);
        $this->company->refresh();
        Flux::modal('fiscal-year-close-confirm')->close();
    }

    private function blockerFor(string $start, CarbonImmutable $end, bool $complete, bool $closed, ?string $oldestOpen): ?string
    {
        if ($closed) {
            return null;
        }

        if (! $complete) {
            return __('This fiscal year is still in progress.');
        }

        if ($oldestOpen !== null && $start !== $oldestOpen) {
            return __('Close :year first. Fiscal years close in order.', ['year' => $oldestOpen]);
        }

        if ($this->equityAccount === null) {
            return $this->company->organization_type?->isNonProfit()
                ? __('Add an unrestricted net assets account before closing the fiscal year.')
                : __('Add a retained earnings account before closing the fiscal year.');
        }

        $drafts = $this->draftCount($start, $end);

        if ($drafts > 0) {
            return trans_choice(':count draft journal entry must be posted or deleted before closing.|:count draft journal entries must be posted or deleted before closing.', $drafts, ['count' => $drafts]);
        }

        $first = JournalEntry::query()
            ->where('company_id', $this->company->id)
            ->where('is_posted', true)
            ->whereBetween('entry_date', [$start, $end->toDateString()])
            ->min('entry_date');

        if ($first !== null) {
            $cursor = CarbonImmutable::parse($first)->startOfMonth();
            $last = $end->startOfMonth();

            while ($cursor->lessThanOrEqualTo($last)) {
                $closed = AccountingPeriodClose::query()
                    ->where('company_id', $this->company->id)
                    ->whereDate('period_start', $cursor->toDateString())
                    ->whereNull('reopened_at')
                    ->whereNotNull('closed_at')
                    ->exists();

                if (! $closed) {
                    return __('Close accounting period :period before closing the fiscal year.', ['period' => $cursor->toDateString()]);
                }

                $cursor = $cursor->addMonth();
            }
        }

        return null;
    }

    /**
     * @return list<array{
     *     start: string,
     *     end: string,
     *     year_start: string,
     *     closed: bool,
     *     complete: bool,
     *     can_close: bool,
     *     can_reopen: bool,
     *     closed_at: string|null,
     *     closed_by: string|null,
     *     blocker: string|null,
     *     has_drafts: bool
     * }>
     */
    #[Computed]
    public function periods(): array
    {
        $calculator = app(ReportCalculator::class);
        $today = $this->company->currentDateTime()->startOfDay();

        $firstDate = JournalEntry::query()
            ->where('company_id', $this->company->id)
            ->where('is_posted', true)
            ->min('entry_date');

        if ($firstDate === null) {
            return [];
        }

        $firstActivity = CarbonImmutable::parse($firstDate)->startOfMonth();
        $yearStart = $calculator->fiscalYearStart($this->company, $today);
        $openYear = collect($this->years)->first(fn (array $year) => ! $year['closed'] && $year['complete']);

        if ($openYear !== null) {
            $yearStart = CarbonImmutable::parse($openYear['start']);
        }

        $yearEnd = $calculator->fiscalYearEnd($this->company, $yearStart);
        $cursor = $firstActivity->greaterThan($yearStart) ? $firstActivity : $yearStart->copy()->startOfMonth();
        $closes = AccountingPeriodClose::query()
            ->with('closedBy')
            ->where('company_id', $this->company->id)
            ->get()
            ->keyBy(fn (AccountingPeriodClose $close) => $close->period_start->toDateString());

        $yearClosed = FiscalYearClose::query()
            ->where('company_id', $this->company->id)
            ->whereDate('fiscal_year_start', $yearStart->toDateString())
            ->whereNull('reopened_at')
            ->whereNotNull('closed_at')
            ->exists();

        $rows = [];
        $oldestOpen = null;
        $latestClosed = null;

        while ($cursor->lessThanOrEqualTo($yearEnd) && $cursor->lessThan($today)) {
            $end = $cursor->endOfMonth()->startOfDay();
            $startKey = $cursor->toDateString();
            $close = $closes->get($startKey);
            $closed = ($close?->isClosed() ?? false) || $yearClosed;
            $complete = $end->lessThan($today);

            if ($complete && ! $closed && $oldestOpen === null) {
                $oldestOpen = $startKey;
            }

            if ($closed) {
                $latestClosed = $startKey;
            }

            $drafts = JournalEntry::query()
                ->where('company_id', $this->company->id)
                ->where('is_posted', false)
                ->whereBetween('entry_date', [$startKey, $end->toDateString()])
                ->count();

            $blocker = null;
            if (! $closed && ! $complete) {
                $blocker = __('This accounting period is still in progress.');
            } elseif (! $closed && $yearClosed) {
                $blocker = __('This fiscal year is already closed. Reopen the year before changing its periods.');
            } elseif (! $closed && $oldestOpen !== null && $startKey !== $oldestOpen) {
                $blocker = __('Close :period first. Accounting periods close in order.', ['period' => $oldestOpen]);
            } elseif (! $closed && $drafts > 0) {
                $blocker = __('Post or delete the draft journal entries in this period before closing it.');
            }

            $rows[] = [
                'start' => $startKey,
                'end' => $end->toDateString(),
                'year_start' => $yearStart->toDateString(),
                'closed' => $closed,
                'complete' => $complete,
                'can_close' => false,
                'can_reopen' => false,
                'closed_at' => $closed ? $close?->closed_at?->timezone($this->company->timezone ?: 'UTC')->toDateString() : null,
                'closed_by' => $closed ? $close?->closedBy?->name : null,
                'blocker' => $blocker,
                'has_drafts' => ! $closed && $drafts > 0,
            ];

            $cursor = $cursor->addMonth();
        }

        foreach ($rows as $index => $row) {
            $rows[$index]['can_close'] = $row['complete'] && ! $row['closed'] && $row['start'] === $oldestOpen && $row['blocker'] === null && ! $yearClosed;
            $rows[$index]['can_reopen'] = $row['closed'] && $row['start'] === $latestClosed && ! $yearClosed;
        }

        return $rows;
    }

    private function draftCount(string $start, CarbonImmutable $end): int
    {
        return JournalEntry::query()
            ->where('company_id', $this->company->id)
            ->where('is_posted', false)
            ->whereBetween('entry_date', [$start, $end->toDateString()])
            ->count();
    }
}; ?>

<section class="w-full space-y-6 pb-24">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Close fiscal year') }}</flux:heading>
            <flux:subheading>{{ __('Close each completed accounting period in order, then close the fiscal year to post its profit or loss to equity. A closed date stays blocked until that period or year is reopened.') }}</flux:subheading>
        </div>
        <flux:button variant="filled" icon="cog-6-tooth" :href="route('companies.edit', ['company' => $company->slug])" wire:navigate data-test="fiscal-year-settings-link">
            {{ __('Fiscal year settings') }}
        </flux:button>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        <flux:card class="space-y-1">
            <flux:text size="sm" class="text-muted-foreground">{{ __('Fiscal year start month') }}</flux:text>
            <flux:heading size="lg">{{ $this->fiscalYearStartLabel }}</flux:heading>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Year-end dates follow this setting.') }}</flux:text>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text size="sm" class="text-muted-foreground">{{ __('Books lock') }}</flux:text>
            <flux:heading size="lg"><span dir="ltr" class="inline-block whitespace-nowrap">{{ $company->lock_date ? \App\Support\Locales::displayDate($company->lock_date) : __('Open') }}</span></flux:heading>
            <flux:text size="sm" class="text-muted-foreground">
                @if ($company->lock_date)
                    {!! __('Books locked through :date', ['date' => '<span dir="ltr" class="inline-block whitespace-nowrap">'.e(\App\Support\Locales::displayDate($company->lock_date)).'</span>']) !!}
                @else
                    {{ __('The books are open. No closing date is set.') }}
                @endif
            </flux:text>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text size="sm" class="text-muted-foreground">{{ __('Closing account') }}</flux:text>
            @if ($this->equityAccount)
                <flux:heading size="lg">{{ $this->equityAccount->code }} — {{ $this->equityAccount->displayName() }}</flux:heading>
                <flux:text size="sm" class="text-muted-foreground">{{ __('The year\'s profit or loss posts to this account.') }}</flux:text>
            @else
                <flux:heading size="lg">{{ __('Missing') }}</flux:heading>
                <flux:text size="sm" class="text-red-600">
                    {{ $company->organization_type?->isNonProfit()
                        ? __('Add an unrestricted net assets account before closing the fiscal year.')
                        : __('Add a retained earnings account before closing the fiscal year.') }}
                </flux:text>
            @endif
        </flux:card>
    </div>

    <div class="space-y-3">
        <div>
            <flux:heading size="lg">{{ __('Accounting periods') }}</flux:heading>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Close completed months in order. Closing a month locks the books through its last day.') }}</flux:text>
        </div>
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-start font-medium text-muted-foreground">{{ __('Accounting period') }}</th>
                        <th class="px-4 py-2 text-start font-medium text-muted-foreground">{{ __('Status') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->periods as $period)
                        <tr data-test="accounting-period-row">
                            <td class="px-4 py-3">
                                <div class="whitespace-nowrap font-medium" dir="ltr">{{ \App\Support\Locales::displayDate($period['start']) }} – {{ \App\Support\Locales::displayDate($period['end']) }}</div>
                                @if ($period['closed_at'])
                                    <div class="text-xs text-muted-foreground">{!! __('Closed on :date', ['date' => '<span dir="ltr" class="inline-block whitespace-nowrap">'.e(\App\Support\Locales::displayDate($period['closed_at'])).'</span>']) !!}@if ($period['closed_by']) · {{ $period['closed_by'] }}@endif</div>
                                @endif
                                @if ($period['blocker'])
                                    <div class="mt-1 text-xs text-amber-700">{{ $period['blocker'] }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                @if ($period['closed'])
                                    <flux:badge color="green" size="sm">{{ __('Closed') }}</flux:badge>
                                @elseif (! $period['complete'])
                                    <flux:badge color="zinc" size="sm">{{ __('In progress') }}</flux:badge>
                                @else
                                    <flux:badge color="amber" size="sm">{{ __('Open') }}</flux:badge>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-end">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @if ($period['can_close'])
                                        <flux:button size="sm" variant="primary" wire:click="confirm('{{ $period['start'] }}', 'close-period')" data-test="close-accounting-period">{{ __('Close') }}</flux:button>
                                    @elseif ($period['can_reopen'])
                                        <flux:button size="sm" variant="filled" wire:click="confirm('{{ $period['start'] }}', 'reopen-period')" data-test="reopen-accounting-period">{{ __('Reopen') }}</flux:button>
                                    @endif
                                    @if ($period['has_drafts'])
                                        <flux:button size="sm" variant="ghost" :href="route('journal.index', ['company' => $company->slug, 'status' => 'draft'])" wire:navigate>{{ __('Review drafts') }}</flux:button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-4 py-8 text-center text-muted-foreground">{{ __('No posted activity yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="space-y-3 lg:hidden">
        @forelse ($this->years as $year)
            <div class="rounded-lg border border-border p-4" data-test="fiscal-year-card">
                <div class="flex items-start justify-between gap-3">
                    <div class="whitespace-nowrap font-medium" dir="ltr">{{ \App\Support\Locales::displayDate($year['start']) }} – {{ \App\Support\Locales::displayDate($year['end']) }}</div>
                    @if ($year['closed'])
                        <flux:badge color="green" size="sm">{{ __('Closed') }}</flux:badge>
                    @elseif (! $year['complete'])
                        <flux:badge color="zinc" size="sm">{{ __('In progress') }}</flux:badge>
                    @else
                        <flux:badge color="amber" size="sm">{{ __('Open') }}</flux:badge>
                    @endif
                </div>
                <div class="mt-2 font-mono font-semibold">{{ $this->money($year['net_income']) }}</div>
                @if ($year['closed_at'])
                    <flux:text size="sm" class="mt-1 text-muted-foreground">{!! __('Closed on :date', ['date' => '<span dir="ltr" class="inline-block whitespace-nowrap">'.e(\App\Support\Locales::displayDate($year['closed_at'])).'</span>']) !!}@if ($year['closed_by']) · {{ $year['closed_by'] }}@endif</flux:text>
                @endif
                @if ($year['blocker'])
                    <flux:text size="sm" class="mt-2 text-amber-700">{{ $year['blocker'] }}</flux:text>
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    <flux:button size="sm" variant="ghost" :href="route('reports.income-statement', ['company' => $company->slug, 'start' => $year['start'], 'end' => $year['end']])" wire:navigate>{{ __('Income statement') }}</flux:button>
                    <flux:button size="sm" variant="ghost" :href="route('reports.trial-balance', ['company' => $company->slug, 'as_of' => $year['end']])" wire:navigate>{{ __('Trial balance') }}</flux:button>
                    <flux:button size="sm" variant="ghost" :href="route('reports.balance-sheet', ['company' => $company->slug, 'as_of' => $year['end']])" wire:navigate>{{ __('Balance sheet') }}</flux:button>
                    @if ($year['can_close'])
                        <flux:button size="sm" variant="primary" wire:click="confirm('{{ $year['start'] }}', 'close')" data-test="close-fiscal-year">{{ __('Close') }}</flux:button>
                    @elseif ($year['can_reopen'])
                        <flux:button size="sm" variant="filled" wire:click="confirm('{{ $year['start'] }}', 'reopen')" data-test="reopen-fiscal-year">{{ __('Reopen') }}</flux:button>
                    @endif
                    @if ($year['journal_id'])
                        <flux:button size="sm" variant="ghost" :href="route('journal.show', ['company' => $company->slug, 'entry' => $year['journal_id']])" wire:navigate>{{ __('View entry') }}</flux:button>
                    @endif
                    @if ($year['has_drafts'])
                        <flux:button size="sm" variant="ghost" :href="route('journal.index', ['company' => $company->slug, 'status' => 'draft'])" wire:navigate>{{ __('Review drafts') }}</flux:button>
                    @endif
                </div>
            </div>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ __('No posted activity yet.') }}</flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-start font-medium text-muted-foreground">{{ __('Fiscal year') }}</th>
                    <th class="px-4 py-2 text-end font-medium text-muted-foreground">{{ __('Net income') }}</th>
                    <th class="px-4 py-2 text-start font-medium text-muted-foreground">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-start font-medium text-muted-foreground">{{ __('Reports') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->years as $year)
                    <tr data-test="fiscal-year-row">
                        <td class="px-4 py-3">
                            <div class="whitespace-nowrap font-medium" dir="ltr">{{ \App\Support\Locales::displayDate($year['start']) }} – {{ \App\Support\Locales::displayDate($year['end']) }}</div>
                            @if ($year['closed_at'])
                                <div class="text-xs text-muted-foreground">{!! __('Closed on :date', ['date' => '<span dir="ltr" class="inline-block whitespace-nowrap">'.e(\App\Support\Locales::displayDate($year['closed_at'])).'</span>']) !!}@if ($year['closed_by']) · {{ $year['closed_by'] }}@endif</div>
                            @endif
                            @if ($year['blocker'])
                                <div class="mt-1 text-xs text-amber-700">{{ $year['blocker'] }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-end font-mono">{{ $this->money($year['net_income']) }}</td>
                        <td class="px-4 py-3">
                            @if ($year['closed'])
                                <flux:badge color="green" size="sm">{{ __('Closed') }}</flux:badge>
                            @elseif (! $year['complete'])
                                <flux:badge color="zinc" size="sm">{{ __('In progress') }}</flux:badge>
                            @else
                                <flux:badge color="amber" size="sm">{{ __('Open') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-2">
                                <flux:link :href="route('reports.income-statement', ['company' => $company->slug, 'start' => $year['start'], 'end' => $year['end']])" wire:navigate>{{ __('Income statement') }}</flux:link>
                                <flux:link :href="route('reports.trial-balance', ['company' => $company->slug, 'as_of' => $year['end']])" wire:navigate>{{ __('Trial balance') }}</flux:link>
                                <flux:link :href="route('reports.balance-sheet', ['company' => $company->slug, 'as_of' => $year['end']])" wire:navigate>{{ __('Balance sheet') }}</flux:link>
                            </div>
                        </td>
                        <td class="px-4 py-3 text-end">
                            <div class="flex flex-wrap justify-end gap-2">
                                @if ($year['can_close'])
                                    <flux:button size="sm" variant="primary" wire:click="confirm('{{ $year['start'] }}', 'close')" data-test="close-fiscal-year">{{ __('Close') }}</flux:button>
                                @elseif ($year['can_reopen'])
                                    <flux:button size="sm" variant="filled" wire:click="confirm('{{ $year['start'] }}', 'reopen')" data-test="reopen-fiscal-year">{{ __('Reopen') }}</flux:button>
                                @endif
                                @if ($year['journal_id'])
                                    <flux:button size="sm" variant="ghost" :href="route('journal.show', ['company' => $company->slug, 'entry' => $year['journal_id']])" wire:navigate>{{ __('View entry') }}</flux:button>
                                @endif
                                @if ($year['has_drafts'])
                                    <flux:button size="sm" variant="ghost" :href="route('journal.index', ['company' => $company->slug, 'status' => 'draft'])" wire:navigate>{{ __('Review drafts') }}</flux:button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ __('No posted activity yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <flux:modal name="fiscal-year-close-confirm" focusable class="max-w-lg">
        <form wire:submit="submit" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ match ($pendingAction) {
                        'reopen' => __('Reopen fiscal year'),
                        'close-period' => __('Close accounting period'),
                        'reopen-period' => __('Reopen accounting period'),
                        default => __('Close fiscal year'),
                    } }}
                </flux:heading>
                <flux:subheading>
                    {{ match ($pendingAction) {
                        'reopen' => __('Reopening reverses the closing entry and restores the previous lock.'),
                        'close-period' => __('Closing a period locks the books through the last day of that month.'),
                        'reopen-period' => __('Reopening the latest closed period restores the lock that close replaced.'),
                        default => __('Closing posts the year\'s result to equity and locks the books through the year-end date.'),
                    } }}
                </flux:subheading>
            </div>

            @if (in_array($pendingAction, ['close-period', 'reopen-period'], true) && $pendingStart)
                <div class="rounded-lg border border-border p-4 text-sm">
                    <div class="flex justify-between gap-4">
                        <span class="text-muted-foreground">{{ __('Accounting period') }}</span>
                        <span dir="ltr">{{ $pendingStart }}</span>
                    </div>
                </div>
            @elseif ($this->pendingYear)
                <div class="rounded-lg border border-border p-4 text-sm">
                    <div class="flex justify-between gap-4">
                        <span class="text-muted-foreground">{{ __('Fiscal year') }}</span>
                        <span dir="ltr">{{ \App\Support\Locales::displayDate($this->pendingYear['start']) }} – {{ \App\Support\Locales::displayDate($this->pendingYear['end']) }}</span>
                    </div>
                    <div class="mt-2 flex justify-between gap-4">
                        <span class="text-muted-foreground">{{ __('Net income') }}</span>
                        <span class="font-mono">{{ $this->money($this->pendingYear['net_income']) }}</span>
                    </div>
                    @if ($pendingAction === 'close' && $this->equityAccount)
                        <div class="mt-2 flex justify-between gap-4">
                            <span class="text-muted-foreground">{{ __('Closing account') }}</span>
                            <span>{{ $this->equityAccount->displayName() }}</span>
                        </div>
                    @endif
                </div>
            @endif

            <flux:input
                type="password"
                wire:model="password"
                :label="__('Your account password')"
                autocomplete="current-password"
                data-test="fiscal-year-close-password"
            />

            @error('password')
                <flux:text class="text-red-600">{{ $message }}</flux:text>
            @enderror

            @error('pendingStart')
                <flux:text class="text-red-600">{{ $message }}</flux:text>
            @enderror

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="fiscal-year-close-submit">{{ __('Confirm') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
