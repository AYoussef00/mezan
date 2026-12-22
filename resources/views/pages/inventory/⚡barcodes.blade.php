<?php

use App\Actions\Inventory\SaveItemCodes;
use App\Enums\Section;
use App\Models\Company;
use App\Models\Item;
use App\Services\Inventory\BarcodeResolver;
use App\Services\Printing\BarcodeLabels;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Barcodes & labels')] class extends Component
{
    public Company $company;

    #[Url(as: 'item')]
    public ?int $itemId = null;
    public string $scan = '';
    public string $search = '';
    public string $base = '';
    public string $pack = '';
    public string $factor = '';
    public string $unit = '';
    public string $code = '';
    public string $type = 'code128';
    public ?int $barcodeId = null;
    public string $source = 'item';
    public string $format = 'a4';
    public int $copies = 1;
    public string $billSearch = '';
    public ?int $billId = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
        abort_unless($company->sectionEnabled(Section::Inventory) && auth()->user()?->canAccessSection($company, Section::Inventory), 403);
        if ($this->itemId) {
            $this->selectItem($this->itemId);
        }
    }

    #[Computed]
    public function canManage(): bool
    {
        return $this->company->sectionEnabled(Section::Lists) && auth()->user()?->canAccessSection($this->company, Section::Lists);
    }

    #[Computed]
    public function canPrintBills(): bool
    {
        return $this->company->sectionEnabled(Section::Vendors) && auth()->user()?->canAccessSection($this->company, Section::Vendors);
    }

    private function catalogue()
    {
        return Item::where('company_id', $this->company->id)->where('is_active', true);
    }

    #[Computed]
    public function results()
    {
        $term = '%'.trim($this->search).'%';

        return $this->catalogue()->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('sku', 'like', $term)
            ->orWhereHas('barcodes', fn ($codes) => $codes->where('code', 'like', $term)))
            ->orderBy('name')->limit(40)->get(['id', 'name', 'sku']);
    }

    #[Computed]
    public function selected(): ?Item
    {
        return $this->itemId ? $this->catalogue()->with(['units', 'barcodes.unit'])->findOrFail($this->itemId) : null;
    }

    #[Computed]
    public function bills()
    {
        return app(BarcodeLabels::class)->bills($this->company)
            ->where('bill_no', 'like', '%'.trim($this->billSearch).'%')->limit(40)->get();
    }

    public function updatedBillSearch(): void
    {
        $this->billId = null;
    }

    public function selectItem(int $id): void
    {
        $this->resetValidation();
        $this->reset(['base', 'pack', 'factor', 'unit', 'code', 'type', 'barcodeId', 'source']);
        $this->itemId = $id;
        unset($this->selected);
        $this->barcodeId = $this->selected->barcodes->firstWhere('is_active', true)?->id;
    }

    public function lookup(): void
    {
        $this->validate(['scan' => 'required|string|max:255']);
        $match = BarcodeResolver::resolve($this->company->id, $this->scan);
        if (! $match) {
            $this->addError('scan', __('inventory_barcodes.no_match'));

            return;
        }
        $this->selectItem($match['item_id']);
        $this->barcodeId = $this->selected->barcodes->firstWhere('code', '===', rtrim($this->scan, "\r\n"))?->id;
        $this->scan = '';
        Flux::toast(text: $match['name'].' · '.$match['unit'].' × '.$match['quantity']);
    }

    public function addUnit(): void
    {
        abort_unless($this->canManage && $this->selected, 403);
        $this->validate(['pack' => 'required|string|max:40', 'factor' => 'required|numeric|gt:0']);
        app(SaveItemCodes::class)->handle($this->selected, [
            'base_unit' => $this->base, 'units' => [['name' => $this->pack, 'factor' => $this->factor]],
        ]);
        $this->unit = trim($this->pack);
        $this->reset(['pack', 'factor', 'base']);
        unset($this->selected);
        Flux::toast(variant: 'success', text: __('inventory_barcodes.saved'));
    }

    public function addCode(): void
    {
        abort_unless($this->canManage && $this->selected, 403);
        $this->validate(['code' => 'required|string|max:48', 'type' => 'required|in:code128,gtin']);
        app(SaveItemCodes::class)->handle($this->selected, [
            'base_unit' => $this->base,
            'barcodes' => [['code' => $this->code, 'type' => $this->type, 'unit' => $this->unit !== '' ? $this->unit : null, 'is_active' => true]],
        ]);
        unset($this->selected);
        $this->barcodeId = $this->selected->barcodes->firstWhere('code', '===', $this->code)->id;
        $this->reset(['code', 'base', 'source']);
        Flux::toast(variant: 'success', text: __('inventory_barcodes.saved'));
    }

    public function generate(): void
    {
        abort_unless($this->canManage && $this->selected, 403);
        $this->code = 'LL'.strtoupper(bin2hex(random_bytes(6)));
        $this->type = 'code128';
    }

    public function setActive(int $id, bool $active): void
    {
        abort_unless($this->canManage && $this->selected, 403);
        $this->selected->barcodes()->where('company_id', $this->company->id)->findOrFail($id)->update(['is_active' => $active]);
        unset($this->selected);
        $this->barcodeId = $this->selected->barcodes->firstWhere('is_active', true)?->id;
    }

    public function download(BarcodeLabels $labels)
    {
        $this->validate(['source' => 'required|in:item,bill', 'format' => 'required|in:a4,thermal']);
        if ($this->source === 'bill') {
            $this->validate(['billId' => 'required|integer']);
            $pdf = $labels->forBill($this->company, $this->billId, $this->format);
        } else {
            $this->validate(['barcodeId' => 'required|integer', 'copies' => 'required|integer|min:1|max:500']);
            abort_unless($this->selected?->barcodes->contains('id', $this->barcodeId), 404);
            $pdf = $labels->forItem($this->company, $this->barcodeId, $this->copies, $this->format);
        }

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf;
        }, 'labels-'.$this->format.'.pdf', ['Content-Type' => 'application/pdf']);
    }
}; ?>

<section class="mx-auto w-full max-w-6xl space-y-6" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('inventory_barcodes.title') }}</flux:heading>
            <flux:subheading>{{ __('inventory_barcodes.subtitle') }}</flux:subheading>
        </div>
        <flux:button :href="route('inventory.index', $company)" icon="archive-box" wire:navigate>{{ __('inventory_barcodes.stock') }}</flux:button>
    </header>
    <form wire:submit="lookup" class="flex flex-wrap items-start gap-3">
        <div class="min-w-48 flex-1">
            <flux:input wire:model="scan" icon="magnifying-glass" :placeholder="__('inventory_barcodes.scan')" :aria-label="__('inventory_barcodes.scan')" autocomplete="off" autofocus />
        </div>
        <flux:button variant="primary" type="submit">{{ __('inventory_barcodes.lookup') }}</flux:button>
    </form>
    @if ($errors->any())
        <p class="rounded-lg border border-red-300 p-3 text-sm text-red-700 dark:text-red-300" role="alert">{{ $errors->first() }}</p>
    @endif
    <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(18rem,22rem)]">
        <div class="space-y-5">
            <flux:card class="space-y-4">
                <flux:input wire:model.live.debounce.300ms="search" :label="__('inventory_barcodes.catalogue')" :placeholder="__('inventory_barcodes.search')" clearable />
                <div class="max-h-44 divide-y divide-border overflow-y-auto rounded-lg border border-border">
                    @forelse ($this->results as $result)
                        <button type="button" wire:key="result-{{ $result->id }}" wire:click="selectItem({{ $result->id }})" aria-pressed="{{ $itemId === $result->id ? 'true' : 'false' }}" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-start text-sm hover:bg-muted focus-visible:outline-offset-[-2px] aria-pressed:bg-muted aria-pressed:font-semibold">
                            <span>{{ $result->name }}</span><span class="font-mono text-xs text-muted-foreground" dir="ltr">{{ $result->sku }}</span>
                        </button>
                    @empty
                        <p class="p-4 text-sm text-muted-foreground">{{ __('inventory_barcodes.no_match') }}</p>
                    @endforelse
                </div>
            </flux:card>
            @if ($item = $this->selected)
                <flux:card class="space-y-5" wire:key="codes-{{ $item->id }}">
                    <div>
                        <flux:heading size="lg">{{ $item->name }}</flux:heading>
                        <flux:text>{{ $item->sku }}</flux:text>
                    </div>
                    @if ($item->units->isEmpty() && $this->canManage)
                        <flux:input wire:model="base" :label="__('inventory_barcodes.base')" placeholder="each" maxlength="40" />
                    @else
                        <div class="flex flex-wrap gap-2 text-sm">
                            <span class="font-medium">{{ __('inventory_barcodes.base') }}: {{ $item->baseUnitName() }}</span>
                            @foreach ($item->units->where('is_base', false) as $u)
                                <span class="rounded bg-muted px-2">{{ $u->name }} × {{ (float) $u->factor }}</span>
                            @endforeach
                        </div>
                    @endif
                    @if ($this->canManage)
                        <form wire:submit="addUnit" class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
                            <flux:input wire:model="pack" :label="__('inventory_barcodes.pack')" :placeholder="__('inventory_barcodes.pack_example')" maxlength="40" />
                            <flux:input wire:model="factor" :label="__('inventory_barcodes.factor')" type="number" min="0.0001" step="0.0001" placeholder="12" />
                            <flux:button type="submit" icon="plus">{{ __('inventory_barcodes.add_unit') }}</flux:button>
                        </form>
                        <flux:separator />
                        <form wire:submit="addCode" class="space-y-3">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <flux:select wire:model="unit" :label="__('inventory_barcodes.unit')">
                                    <option value="">{{ __('inventory_barcodes.base') }}</option>
                                    @foreach ($item->units->where('is_base', false) as $u)
                                        <option value="{{ $u->name }}">{{ $u->name }} × {{ (float) $u->factor }}</option>
                                    @endforeach
                                </flux:select>
                                <flux:select wire:model="type" :label="__('inventory_barcodes.type')">
                                    <option value="code128">{{ __('inventory_barcodes.internal') }}</option>
                                    <option value="gtin">GTIN · EAN / UPC</option>
                                </flux:select>
                            </div>
                            <flux:input wire:model="code" :label="__('inventory_barcodes.code')" dir="ltr" maxlength="48" autocomplete="off" />
                            <div class="flex flex-wrap justify-between gap-2">
                                <flux:button wire:click="generate" type="button" variant="ghost" icon="arrow-path">{{ __('inventory_barcodes.generate') }}</flux:button>
                                <flux:button type="submit" variant="primary" icon="plus">{{ __('inventory_barcodes.add_code') }}</flux:button>
                            </div>
                        </form>
                    @endif
                    <ul class="divide-y divide-border">
                        @forelse ($item->barcodes as $b)
                            <li wire:key="code-{{ $b->id }}" class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
                                <div class="min-w-0">
                                    <div dir="ltr" @class(['break-all font-mono', 'line-through opacity-60' => ! $b->is_active])>{{ $b->code }}</div>
                                    <flux:text size="sm">{{ strtoupper($b->type) }} · {{ $b->unit->name }} × {{ (float) $b->unit->factor }}</flux:text>
                                </div>
                                @if ($this->canManage)
                                    <flux:button variant="ghost" size="sm" wire:click="setActive({{ $b->id }}, {{ $b->is_active ? 'false' : 'true' }})">{{ $b->is_active ? __('inventory_barcodes.retire') : __('inventory_barcodes.restore') }}</flux:button>
                                @endif
                            </li>
                        @empty
                            <li class="text-sm text-muted-foreground">{{ __('inventory_barcodes.empty') }}</li>
                        @endforelse
                    </ul>
                </flux:card>
            @else
                <p class="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">{{ __('inventory_barcodes.choose') }}</p>
            @endif
        </div>
        <flux:card>
            <form wire:submit="download" class="space-y-4">
                <flux:heading size="lg">{{ __('inventory_barcodes.print') }}</flux:heading>
                @if ($this->canPrintBills)
                    <flux:select wire:model.live="source" :label="__('inventory_barcodes.source')">
                        <option value="item">{{ __('inventory_barcodes.item') }}</option>
                        <option value="bill">{{ __('inventory_barcodes.bill') }}</option>
                    </flux:select>
                @endif
                @if ($source === 'bill' && $this->canPrintBills)
                    <flux:input wire:model.live.debounce.300ms="billSearch" :label="__('inventory_barcodes.bill_search')" />
                    <flux:select wire:model.live="billId" :label="__('inventory_barcodes.bill')">
                        <option value="">—</option>
                        @foreach ($this->bills as $bill)
                            <option value="{{ $bill->id }}">{{ $bill->bill_no }} · {{ $bill->bill_date->toDateString() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:text size="sm">{{ __('inventory_barcodes.bill_help') }}</flux:text>
                @else
                    <flux:select wire:model.live="barcodeId" :label="__('inventory_barcodes.code')" wire:key="print-{{ $itemId }}">
                        <option value="">—</option>
                        @foreach ($this->selected?->barcodes->where('is_active', true) ?? [] as $opt)
                            <option value="{{ $opt->id }}">{{ $opt->code }} · {{ $opt->unit->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input type="number" min="1" max="500" wire:model="copies" :label="__('inventory_barcodes.copies')" />
                @endif
                <flux:select wire:model="format" :label="__('inventory_barcodes.paper')">
                    <option value="a4">{{ __('inventory_barcodes.a4') }}</option>
                    <option value="thermal">{{ __('inventory_barcodes.thermal') }}</option>
                </flux:select>
                <flux:button class="w-full" type="submit" variant="primary" icon="printer" :disabled="$source === 'bill' ? ! $billId : ! $barcodeId">{{ __('inventory_barcodes.download') }}</flux:button>
                <flux:text size="sm">{{ __('inventory_barcodes.scale') }}</flux:text>
            </form>
        </flux:card>
    </div>
</section>
