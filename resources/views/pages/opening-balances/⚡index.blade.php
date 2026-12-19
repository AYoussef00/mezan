<?php

use App\Livewire\Concerns\ImportsCsvList;
use App\Livewire\Concerns\InteractsWithOpeningBalances;
use App\Models\Company;
use App\Models\OpeningBalanceState;
use App\Services\Migration\Importers\CompanyCsvImporter;
use App\Services\OpeningBalances\Importers\FixedAssetsCompanyImporter;
use App\Services\OpeningBalances\Importers\InventoryOpeningBalanceCompanyImporter;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\OpeningBalances\OpeningBalanceStatusBuilder;
use App\Support\Money;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Opening balances')] class extends Component {
    use ImportsCsvList;
    use InteractsWithOpeningBalances;
    use WithFileUploads;

    public Company $company;

    public string $asOfDate = '';

    #[Locked]
    public string $reviewedRevision = '';

    /** Which extra importer the shared CSV modal is currently serving. */
    public string $extraImportKind = 'inventory';

    public function mount(Company $company): void
    {
        abort_unless(auth()->user()?->ownsCompany($company), 403);

        $this->company = $company;
        $this->resolveObState();
        $this->asOfDate = $this->obState->asOf()->toDateString();
    }

    #[Computed]
    public function status(): array
    {
        $status = app(OpeningBalanceStatusBuilder::class)->build($this->obState->refresh());
        $this->reviewedRevision = $status['revision'];

        return $status;
    }

    public function saveAsOf(): void
    {
        if (! $this->obEditable()) {
            return;
        }

        $this->validate(['asOfDate' => ['required', 'date']]);

        if ($this->obState->asOf()->toDateString() === $this->asOfDate) {
            return;
        }

        if ($this->editDraft(fn (OpeningBalanceState $draft) => $draft->update(['as_of_date' => $this->asOfDate]))) {
            unset($this->status);
            Flux::toast(variant: 'success', text: __('Draft conversion date saved. Bank items keep their original dates.'));
        }
    }

    public function finalize(): void
    {
        $this->resetErrorBag('finalize');
        if ($this->asOfDate !== $this->obState->refresh()->asOf()->toDateString()) {
            $this->addError('finalize', __('Save or reload the conversion date before finalizing.'));

            return;
        }
        try {
            app(OpeningBalanceJournalSynchronizer::class)->finalize($this->obState, $this->reviewedRevision);
        } catch (RuntimeException $e) {
            $this->addError('finalize', $e->getMessage());

            return;
        } finally {
            $this->obState->refresh();
            unset($this->status, $this->obReadOnly);
        }
        Flux::toast(variant: 'success', text: __('Opening balances finalized — books locked through :date.', ['date' => $this->asOfDate]));
    }

    public function openExtraImport(string $kind): void
    {
        abort_unless(in_array($kind, ['inventory', 'fixed_assets'], true), 404);

        $this->extraImportKind = $kind;
        $this->openImport();
    }

    protected function csvImporter(): CompanyCsvImporter
    {
        return $this->extraImportKind === 'fixed_assets'
            ? app(FixedAssetsCompanyImporter::class)
            : app(InventoryOpeningBalanceCompanyImporter::class);
    }

    protected function csvImportModalName(): string
    {
        return 'ob-extra-import';
    }

    protected function csvImportLabelPlural(): string
    {
        return $this->extraImportKind === 'fixed_assets' ? __('fixed assets') : __('inventory items');
    }

    public function money(int $cents): string
    {
        return Money::fromCents($cents, $this->company->currency_code ?? 'CAD')->format();
    }
}; ?>

<section class="w-full">
    @include('partials.opening-balances-heading')

    @php($s = $this->status)

    <div class="grid gap-6 lg:grid-cols-3">
        {{-- As-of + actions --}}
        <flux:card class="space-y-4">
            <flux:heading size="lg">{{ __('Conversion date') }}</flux:heading>
            <flux:text>{{ __('The date your balances are carried over as of — usually your last fiscal year-end in the old system.') }}</flux:text>
            <div class="flex items-end gap-2">
                <flux:input type="date" wire:model="asOfDate" :label="__('As of')" :disabled="$this->obReadOnly" data-test="ob-as-of" />
                <flux:button wire:click="saveAsOf" :disabled="$this->obReadOnly" data-test="ob-save-as-of">{{ __('Save') }}</flux:button>
            </div>

            @unless ($this->obReadOnly)
                <flux:button variant="filled" wire:click="finalize" wire:confirm="{{ __('Post all opening drafts and lock the books through the conversion date? This cannot be undone.') }}" data-test="ob-finalize">
                    {{ __('Finalize & lock') }}
                </flux:button>
            @endunless
            @error('finalize') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        </flux:card>

        {{-- Draft TB summary --}}
        <flux:card class="space-y-3">
            <flux:heading size="lg">{{ __('Draft trial balance') }}</flux:heading>
            <div class="text-sm space-y-1">
                <div class="flex justify-between"><span>{{ __('Targets (debits)') }}</span><span class="tabular-nums">{{ $this->money($s['targets']['debit']) }}</span></div>
                <div class="flex justify-between"><span>{{ __('Targets (credits)') }}</span><span class="tabular-nums">{{ $this->money($s['targets']['credit']) }}</span></div>
                <div class="flex justify-between font-medium {{ $s['targets']['imbalance'] === 0 ? 'text-emerald-600' : 'text-amber-600' }}" data-test="ob-tb-imbalance">
                    <span>{{ __('Imbalance') }}</span><span class="tabular-nums">{{ $this->money($s['targets']['imbalance']) }}</span>
                </div>
            </div>
            <flux:button size="sm" variant="filled" :href="route('opening-balances.trial-balance', ['company' => $company->slug])" wire:navigate>
                {{ __('View trial balance') }}
            </flux:button>
        </flux:card>

        {{-- OBE residual --}}
        <flux:card class="space-y-3" data-test="ob-residual-card">
            <flux:heading size="lg">{{ __('Unexplained balance') }}</flux:heading>
            <div class="text-3xl font-semibold tabular-nums {{ $s['obe']['residual'] === 0 ? 'text-emerald-600' : 'text-amber-600' }}" data-test="ob-residual">
                {{ $this->money($s['obe']['residual']) }}
            </div>
            <flux:text>
                {{ $s['obe']['residual'] === 0
                    ? __('No projected difference in Opening Balance Equity.')
                    : __('Review the projected difference in Opening Balance Equity before finalizing.') }}
            </flux:text>
        </flux:card>
    </div>

    @if ($s['rows'])
        <flux:card class="mt-6 space-y-3 overflow-x-auto" data-test="ob-projection">
            <flux:heading size="lg">{{ __('Opening balances — debit positive, credit negative') }}</flux:heading>
            <table class="w-full text-sm text-right tabular-nums">
                <thead><tr>
                    <th class="text-left">{{ __('Account') }}</th><th>{{ __('Target') }}</th>
                    <th>{{ __('Posted') }}</th><th>{{ __('Target less posted') }}</th><th>{{ __('Projected') }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($s['rows'] as $row)
                        <tr class="border-t">
                            <td class="text-left">{{ $row['code'] }} — {{ $row['name'] }}</td>
                            @foreach (['target', 'actual', 'variance', 'projected'] as $field)
                                <td>{{ $this->money($row[$field]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @foreach ($s['errors'] as $issue)
                <flux:text class="text-amber-600">{{ $issue }}</flux:text>
            @endforeach
        </flux:card>
    @endif

    {{-- AR / AP ties --}}
    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        @foreach ([['ar', __('Customers owe you (AR)'), 'opening-balances.receivables'], ['ap', __('You owe vendors (AP)'), 'opening-balances.payables']] as [$key, $label, $routeName])
            @php($block = $s[$key])
            <flux:card class="space-y-3" data-test="ob-{{ $key }}-card">
                <flux:heading size="lg">{{ $label }}</flux:heading>
                <div class="text-sm space-y-1">
                    <div class="flex justify-between"><span>{{ __('Draft target') }}</span><span class="tabular-nums">{{ $this->money(abs($block['target'])) }}</span></div>
                    <div class="flex justify-between"><span>{{ __('Entered per contact') }}</span><span class="tabular-nums">{{ $this->money($block['detail']) }}</span></div>
                    @php($variance = ($key === 'ap' ? -$block['target'] : $block['target']) - ($key === 'ap' ? -$block['projected'] : $block['projected']))
                    <div class="flex justify-between font-medium {{ $variance === 0 ? 'text-emerald-600' : 'text-amber-600' }}" data-test="ob-{{ $key }}-variance">
                        <span>{{ __('Still to explain') }}</span><span class="tabular-nums">{{ $this->money(abs($variance)) }}</span>
                    </div>
                </div>
                <flux:button size="sm" variant="filled" :href="route($routeName, ['company' => $company->slug])" wire:navigate>
                    {{ __('View balances') }}
                </flux:button>
            </flux:card>
        @endforeach
    </div>

    {{-- Banks --}}
    @if ($s['banks'] !== [])
        <flux:card class="mt-6 space-y-3">
            <flux:heading size="lg">{{ __('Bank accounts') }}</flux:heading>
            <flux:text>{{ __('When you run each account’s first reconciliation, use the statement-side figure below as the beginning balance — finalizing marks the opening entry’s bank line cleared.') }}</flux:text>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-2 pr-3 font-medium">{{ __('Account') }}</th>
                            <th class="py-2 pr-3 text-right font-medium">{{ __('Book balance (target)') }}</th>
                            <th class="py-2 pr-3 text-right font-medium">{{ __('Outstanding cheques') }}</th>
                            <th class="py-2 pr-3 text-right font-medium">{{ __('Deposits in transit') }}</th>
                            <th class="py-2 text-right font-medium">{{ __('First rec beginning balance') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($s['banks'] as $bank)
                            <tr class="border-t border-zinc-100 dark:border-zinc-800" data-test="ob-bank-row">
                                <td class="py-2 pr-3">{{ $bank['code'] }} — {{ $bank['name'] }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $this->money($bank['book_target']) }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $this->money($bank['outstanding_cheques']) }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $this->money($bank['deposits_in_transit']) }}</td>
                                <td class="py-2 text-right font-medium tabular-nums" data-test="ob-bank-statement-side">{{ $this->money($bank['statement_side']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </flux:card>
    @endif

    {{-- Inventory / fixed assets --}}
    <flux:card class="mt-6 space-y-4">
        <flux:heading size="lg">{{ __('Independent imports — committed immediately') }}</flux:heading>
        <div class="grid gap-4 lg:grid-cols-3 text-sm">
            <div class="space-y-2">
                <flux:heading size="sm">{{ __('Inventory on hand') }}</flux:heading>
                <flux:text>{{ __('Load item quantities and values as of the conversion date.') }}</flux:text>
                <div class="flex gap-2">
                    <flux:button size="sm" variant="filled" wire:click="openExtraImport('inventory')" :disabled="$this->obReadOnly" data-test="ob-import-inventory">{{ __('Import CSV') }}</flux:button>
                    <flux:button size="sm" variant="ghost" :href="route('inventory.index', ['company' => $company->slug])" wire:navigate>{{ __('Stock on hand') }}</flux:button>
                </div>
            </div>
            <div class="space-y-2">
                <flux:heading size="sm">{{ __('Fixed assets') }}</flux:heading>
                <flux:text>{{ __('Cost and accumulated depreciation per asset — posted immediately, separately from this draft.') }}</flux:text>
                <div class="flex gap-2">
                    <flux:button size="sm" variant="filled" wire:click="openExtraImport('fixed_assets')" :disabled="$this->obReadOnly" data-test="ob-import-assets">{{ __('Import CSV') }}</flux:button>
                    <flux:button size="sm" variant="ghost" :href="route('assets.index', ['company' => $company->slug])" wire:navigate>{{ __('Fixed assets') }}</flux:button>
                </div>
            </div>
        </div>
    </flux:card>

    <x-csv-import-modal
        name="ob-extra-import"
        :template-url="route('opening-balances.template', ['company' => $company->slug, 'step' => $extraImportKind === 'fixed_assets' ? 'fixed_assets' : 'inventory'])"
        :subtitle="$extraImportKind === 'fixed_assets'
            ? __('Fixed assets with cost and accumulated depreciation, posted at the as-of date.')
            : __('Inventory quantities on hand at the as-of date.')"
        :preview-rows="$importPreviewRows"
        :row-errors="$importErrors"
        :summary="$importSummary"
        :creatable-count="$this->importCreatableCount"
        :has-file="(bool) $importFile"
    />
</section>
