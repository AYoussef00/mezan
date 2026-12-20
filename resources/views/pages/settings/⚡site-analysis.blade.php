<?php

use App\Models\SiteVisit;
use App\Support\Seo\MarketingPageCatalog;
use App\Support\Seo\SeoAuditor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Site analysis')] class extends Component {
    use WithPagination;

    #[Url(as: 'range')]
    public string $range = '30';

    #[Url(as: 'page_preview')]
    public string $previewSlug = 'home';

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        if (MarketingPageCatalog::findBySlug($this->previewSlug) === null) {
            $this->previewSlug = 'home';
        }

        if (! in_array($this->range, ['7', '30', '90', 'all'], true)) {
            $this->range = '30';
        }
    }

    public function updatedRange(): void
    {
        $this->resetPage();
    }

    public function refreshAudit(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        app(SeoAuditor::class)->audit(fresh: true);
        unset($this->audit);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function audit(): array
    {
        return app(SeoAuditor::class)->audit();
    }

    /**
     * @return array{visits: int, unique: int, today: int, unique_today: int}
     */
    #[Computed]
    public function stats(): array
    {
        $query = $this->visitsQuery();

        return [
            'visits' => (clone $query)->count(),
            'unique' => (clone $query)->distinct('visitor_hash')->count('visitor_hash'),
            'today' => SiteVisit::query()->where('visited_at', '>=', now()->startOfDay())->count(),
            'unique_today' => SiteVisit::query()
                ->where('visited_at', '>=', now()->startOfDay())
                ->distinct('visitor_hash')
                ->count('visitor_hash'),
        ];
    }

    /**
     * @return list<array{label: string, visits: int}>
     */
    #[Computed]
    public function countries(): array
    {
        return $this->visitsQuery()
            ->selectRaw('country_code, is_local, count(*) as visits')
            ->groupBy('country_code', 'is_local')
            ->orderByDesc('visits')
            ->limit(8)
            ->get()
            ->map(function (SiteVisit $row): array {
                $visit = new SiteVisit([
                    'country_code' => $row->country_code,
                    'is_local' => $row->is_local,
                ]);

                return [
                    'label' => $visit->countryLabel(),
                    'visits' => (int) $row->visits,
                ];
            })
            ->all();
    }

    #[Computed]
    public function visits(): LengthAwarePaginator
    {
        return $this->visitsQuery()
            ->orderByDesc('visited_at')
            ->paginate(25);
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function preview(): ?array
    {
        return $this->audit['pages'][$this->previewSlug] ?? $this->audit['pages']['home'] ?? null;
    }

    public function gradeLabel(): string
    {
        return match ($this->audit['grade']) {
            'excellent' => __('Excellent'),
            'good' => __('Good'),
            'fair' => __('Fair'),
            default => __('Weak'),
        };
    }

    public function scoreColor(): string
    {
        return match (true) {
            $this->audit['score'] >= 75 => 'text-emerald-600',
            $this->audit['score'] >= 60 => 'text-amber-600',
            default => 'text-red-600',
        };
    }

    private function visitsQuery(): Builder
    {
        $query = SiteVisit::query();

        if ($this->range !== 'all') {
            $query->where('visited_at', '>=', now()->subDays((int) $this->range)->startOfDay());
        }

        return $query;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Site analysis') }}</flux:heading>

    <x-pages::settings.layout
        :heading="__('Site analysis')"
        :subheading="__('SEO score, search appearance, and public website visits')"
        contentClass="max-w-5xl"
    >
        <div class="my-6 space-y-8">
            <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
                <div class="rounded-xl border border-border p-5 text-center">
                    <flux:text class="text-xs text-muted-foreground">{{ __('SEO score') }}</flux:text>
                    <div class="mt-2 text-5xl font-semibold {{ $this->scoreColor() }}" data-test="seo-score">
                        {{ $this->audit['score'] }}
                    </div>
                    <flux:text class="mt-1 text-sm">{{ $this->gradeLabel() }}</flux:text>
                    <flux:text class="mt-3 block text-xs text-muted-foreground">
                        {{ __(':passed passed · :failed failed · :warnings warnings', [
                            'passed' => $this->audit['passed'],
                            'failed' => $this->audit['failed'],
                            'warnings' => $this->audit['warnings'],
                        ]) }}
                    </flux:text>
                    <flux:button class="mt-4" size="sm" wire:click="refreshAudit" data-test="refresh-seo">
                        {{ __('Refresh analysis') }}
                    </flux:button>
                </div>

                <div class="rounded-xl border border-border p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <flux:heading size="sm">{{ __('What to improve') }}</flux:heading>
                            <flux:text class="mt-1 text-sm text-muted-foreground">
                                {{ __('SEO analysis of the public marketing pages.') }}
                            </flux:text>
                        </div>
                    </div>

                    @if ($this->audit['improvements'] === [])
                        <flux:text class="mt-4 block text-sm">{{ __('No issues found. The public pages look ready for search.') }}</flux:text>
                    @else
                        <ul class="mt-4 space-y-2" data-test="seo-improvements">
                            @foreach ($this->audit['improvements'] as $improvement)
                                <li class="flex gap-2 text-sm">
                                    <span class="mt-1 size-1.5 shrink-0 rounded-full bg-amber-500"></span>
                                    <span>{{ $improvement }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            <div class="rounded-xl border border-border p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <flux:heading size="sm">{{ __('How the site appears in Google') }}</flux:heading>
                        <flux:text class="mt-1 text-sm text-muted-foreground">
                            {{ __('A preview of the title, link, and description searchers see.') }}
                        </flux:text>
                    </div>
                    <flux:select wire:model.live="previewSlug" class="sm:w-64" data-test="serp-page">
                        @foreach (MarketingPageCatalog::all() as $page)
                            <flux:select.option value="{{ $page['slug'] }}">{{ $page['path'] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($this->preview)
                    <div class="mt-5 max-w-2xl rounded-lg bg-white p-4 shadow-sm ring-1 ring-zinc-200" data-test="google-preview" dir="rtl">
                        <div class="flex items-center gap-2 text-sm text-[#202124]">
                            <span class="grid size-7 place-items-center rounded-full bg-zinc-100 text-[10px] font-semibold">m</span>
                            <div class="min-w-0">
                                <div class="truncate text-sm">{{ config('seo.site_name') }}</div>
                                <div class="truncate text-xs text-[#4d5156]" dir="ltr">{{ $this->preview['display_url'] }}</div>
                            </div>
                        </div>
                        <div class="mt-1 text-xl leading-7 text-[#1a0dab]">{{ $this->preview['title'] }}</div>
                        <div class="mt-1 text-sm leading-6 text-[#4d5156]">{{ $this->preview['description'] }}</div>
                    </div>
                @endif
            </div>

            <div>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <flux:heading size="sm">{{ __('Website visits') }}</flux:heading>
                        <flux:text class="mt-1 text-sm text-muted-foreground">
                            {{ __('Guest visits to the public marketing pages, with date, time, and country.') }}
                        </flux:text>
                    </div>
                    <flux:select wire:model.live="range" class="sm:w-48" data-test="visit-range">
                        <flux:select.option value="7">{{ __('Last 7 days') }}</flux:select.option>
                        <flux:select.option value="30">{{ __('Last 30 days') }}</flux:select.option>
                        <flux:select.option value="90">{{ __('Last 90 days') }}</flux:select.option>
                        <flux:select.option value="all">{{ __('All visits') }}</flux:select.option>
                    </flux:select>
                </div>

                <div class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    @foreach ([
                        ['label' => __('Visits'), 'value' => $this->stats['visits']],
                        ['label' => __('Unique visitors'), 'value' => $this->stats['unique']],
                        ['label' => __('Visits today'), 'value' => $this->stats['today']],
                        ['label' => __('Unique visitors today'), 'value' => $this->stats['unique_today']],
                    ] as $card)
                        <div class="rounded-lg border border-border p-4">
                            <flux:text class="text-xs text-muted-foreground">{{ $card['label'] }}</flux:text>
                            <div class="mt-1 text-2xl font-semibold">{{ number_format($card['value']) }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="mt-4 rounded-xl border border-border p-5">
                    <flux:heading size="sm">{{ __('Countries') }}</flux:heading>
                    @if ($this->countries === [])
                        <flux:text class="mt-3 block text-sm text-muted-foreground">{{ __('No visits recorded yet.') }}</flux:text>
                    @else
                        <ul class="mt-3 space-y-2">
                            @foreach ($this->countries as $country)
                                <li class="flex items-center justify-between text-sm">
                                    <span>{{ $country['label'] }}</span>
                                    <span class="font-medium">{{ number_format($country['visits']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <flux:text class="mt-4 block text-xs text-muted-foreground">
                        {{ __('Visitor country is detected from the CDN country header when the site is behind Cloudflare or a similar proxy. Local visits appear as a local network.') }}
                    </flux:text>
                </div>

                <div class="mt-4 overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-4 py-2 text-start font-medium">{{ __('Date') }}</th>
                                <th class="px-4 py-2 text-start font-medium">{{ __('Time') }}</th>
                                <th class="px-4 py-2 text-start font-medium">{{ __('Country') }}</th>
                                <th class="px-4 py-2 text-start font-medium">{{ __('Page') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @php($visitTimezone = auth()->user()?->currentCompany?->timezone ?: config('app.timezone'))
                            @forelse ($this->visits as $visit)
                                <tr wire:key="visit-{{ $visit->id }}" data-test="site-visit-row">
                                    <td class="px-4 py-2">{{ $visit->visited_at->timezone($visitTimezone)->translatedFormat('Y-m-d') }}</td>
                                    <td class="px-4 py-2">{{ $visit->visited_at->timezone($visitTimezone)->translatedFormat('H:i') }}</td>
                                    <td class="px-4 py-2">{{ $visit->countryLabel() }}</td>
                                    <td class="px-4 py-2" dir="ltr">{{ $visit->path }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ __('No visits recorded yet.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="mt-4">
                    {{ $this->visits->links() }}
                </div>

                <flux:text class="mt-3 block text-xs text-muted-foreground">
                    {{ __('The visit log records public marketing page views from guests. Signed-in staff visits are not counted.') }}
                </flux:text>
            </div>
        </div>
    </x-pages::settings.layout>
</section>
