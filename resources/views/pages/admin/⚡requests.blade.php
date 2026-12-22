<?php

use App\Enums\InterestRequestStatus;
use App\Models\InterestRequest;
use App\Support\Marketing\CampaignCatalog;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Site Admin — Requests')] class extends Component {
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    #[Url(as: 'source')]
    public string $sourceFilter = 'all';

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function markReviewed(int $id): void
    {
        $this->authorizedRequest($id)->markReviewed();
        Flux::toast(variant: 'success', text: __('Marked as reviewed.'));
    }

    public function markClosed(int $id): void
    {
        $this->authorizedRequest($id)->markClosed();
        Flux::toast(variant: 'success', text: __('Request closed.'));
    }

    public function markNew(int $id): void
    {
        $this->authorizedRequest($id)->markNew();
        Flux::toast(variant: 'success', text: __('Marked as new.'));
    }

    #[Computed]
    public function requests()
    {
        return InterestRequest::query()
            ->when($this->statusFilter !== 'all', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->sourceFilter !== 'all', fn ($q) => $q->where('source', $this->sourceFilter))
            ->when($this->search !== '', function ($q) {
                $term = '%'.$this->search.'%';
                $q->where(function ($q) use ($term) {
                    $q->where('name', 'like', $term)
                        ->orWhere('company_name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('phone', 'like', $term);
                });
            })
            ->orderByRaw("CASE WHEN status = 'new' THEN 0 WHEN status = 'reviewed' THEN 1 ELSE 2 END")
            ->orderByDesc('created_at')
            ->paginate(25);
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return ['all' => __('All statuses')] + InterestRequestStatus::options();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function sourceOptions(): array
    {
        return ['all' => __('campaigns.admin.all_sources'), 'website' => __('campaigns.admin.website')]
            + collect(CampaignCatalog::slugs())->mapWithKeys(fn (string $slug) => [$slug => __("campaigns.{$slug}.admin_name")])->all();
    }

    /**
     * The ad click behind a lead, e.g. "google / cpc · PMax_POS".
     */
    public function origin(InterestRequest $request): string
    {
        $a = $request->attribution ?? [];
        $line = collect([
            collect([$a['utm_source'] ?? null, $a['utm_medium'] ?? null])->filter()->implode(' / '),
            $a['utm_campaign'] ?? null,
            $a['utm_term'] ?? null,
        ])->filter()->implode(' · ');

        if ($line === '' && (isset($a['gclid']) || isset($a['gbraid']) || isset($a['wbraid']))) {
            return 'Google Ads';
        }

        return $line;
    }

    private function authorizedRequest(int $id): InterestRequest
    {
        abort_unless(auth()->user()?->site_admin, 404);

        return InterestRequest::query()->findOrFail($id);
    }
}; ?>

<x-pages::admin.layout
    :heading="__('Requests')"
    :subheading="__('Registration interest submitted from the marketing site.')"
    content-class="max-w-5xl"
>
    <div class="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center">
        <flux:input
            wire:model.live.debounce.300ms="search"
            placeholder="{{ __('Search name, company, email or phone…') }}"
            icon="magnifying-glass"
            class="sm:max-w-md"
            data-test="request-search"
        />
        <flux:select wire:model.live="statusFilter" class="sm:max-w-[200px]" data-test="request-status-filter">
            @foreach ($this->statusOptions as $value => $label)
                <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="sourceFilter" class="sm:max-w-[220px]" data-test="request-source-filter">
            @foreach ($this->sourceOptions as $value => $label)
                <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <div class="space-y-3 lg:hidden">
        @forelse ($this->requests as $request)
            <div class="rounded-lg border border-border p-4" wire:key="request-card-{{ $request->id }}" data-test="admin-request-row">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="truncate font-medium">{{ $request->name }}</div>
                        <div class="text-sm text-muted-foreground">{{ $request->company_name }}</div>
                    </div>
                    <flux:badge size="sm" :color="$request->status->color()">{{ $request->status->label() }}</flux:badge>
                </div>
                <div class="mt-2 space-y-1 text-sm text-muted-foreground">
                    <div dir="ltr">{{ $request->phone }} · {{ $request->email }}</div>
                    @if ($request->campaign())
                        <div><flux:badge size="sm" color="sky">{{ __("campaigns.{$request->source}.admin_name") }}</flux:badge></div>
                    @endif
                    <div>{{ $request->summary() }}</div>
                    @if ($request->needs)
                        <div>{{ implode(' · ', $request->needs) }}</div>
                    @endif
                    @if ($origin = $this->origin($request))
                        <div class="text-xs" dir="ltr">{{ $origin }}</div>
                    @endif
                    <div>{{ $request->created_at?->diffForHumans() }}</div>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($request->status->isNew())
                        <flux:button size="sm" wire:click="markReviewed({{ $request->id }})" data-test="mark-reviewed">{{ __('Mark reviewed') }}</flux:button>
                    @elseif ($request->status === \App\Enums\InterestRequestStatus::Reviewed)
                        <flux:button size="sm" variant="ghost" wire:click="markNew({{ $request->id }})">{{ __('Mark as new') }}</flux:button>
                    @endif
                    @unless ($request->status === \App\Enums\InterestRequestStatus::Closed)
                        <flux:button size="sm" variant="ghost" wire:click="markClosed({{ $request->id }})" data-test="mark-closed">{{ __('Close') }}</flux:button>
                    @endunless
                </div>
            </div>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ __('No requests found.') }}</flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Name') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Company') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Contact') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Details') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-left font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->requests as $request)
                    <tr wire:key="request-row-{{ $request->id }}" data-test="admin-request-row">
                        <td class="px-4 py-2">
                            <div class="flex items-center gap-2">
                                @if ($request->status->isNew())
                                    <span class="size-2 shrink-0 rounded-full bg-red-500" title="{{ __('New') }}"></span>
                                @endif
                                <span class="font-medium">{{ $request->name }}</span>
                            </div>
                            <div class="text-xs text-muted-foreground">{{ $request->created_at?->diffForHumans() }}</div>
                        </td>
                        <td class="px-4 py-2">{{ $request->company_name }}</td>
                        <td class="px-4 py-2 text-muted-foreground">
                            <div dir="ltr">{{ $request->phone }}</div>
                            <div dir="ltr" class="text-xs">{{ $request->email }}</div>
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">
                            @if ($request->campaign())
                                <flux:badge size="sm" color="sky" class="mb-1">{{ __("campaigns.{$request->source}.admin_name") }}</flux:badge>
                            @endif
                            <div>{{ $request->summary() }}</div>
                            @if ($request->needs)
                                <div class="text-xs">{{ implode(' · ', $request->needs) }}</div>
                            @endif
                            @if ($origin = $this->origin($request))
                                <div class="text-xs" dir="ltr" title="{{ __('campaigns.admin.attribution') }}">{{ $origin }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            <flux:badge size="sm" :color="$request->status->color()">{{ $request->status->label() }}</flux:badge>
                        </td>
                        <td class="px-4 py-2">
                            <div class="flex flex-wrap gap-1">
                                @if ($request->status->isNew())
                                    <flux:button size="sm" wire:click="markReviewed({{ $request->id }})" data-test="mark-reviewed">{{ __('Mark reviewed') }}</flux:button>
                                @elseif ($request->status === \App\Enums\InterestRequestStatus::Reviewed)
                                    <flux:button size="sm" variant="ghost" wire:click="markNew({{ $request->id }})">{{ __('Mark as new') }}</flux:button>
                                @endif
                                @unless ($request->status === \App\Enums\InterestRequestStatus::Closed)
                                    <flux:button size="sm" variant="ghost" wire:click="markClosed({{ $request->id }})" data-test="mark-closed">{{ __('Close') }}</flux:button>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No requests found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->requests->links() }}</div>
</x-pages::admin.layout>
