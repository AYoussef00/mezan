<?php

use App\Models\InterestRequest;
use App\Support\InterestRequestsTable;
use App\Support\Marketing\CampaignCatalog;
use App\Support\Marketing\CampaignContent;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Site Admin — Campaigns')] class extends Component {
    public bool $offerEnabled = false;

    public string $offerEndsOn = '';

    /** @var array{ar: array<string, string>, en: array<string, string>} */
    public array $offer = [];

    public string $ratingScore = '';

    public string $ratingCount = '';

    public string $ratingSource = '';

    /** @var list<array{value: string, ar: string, en: string}> */
    public array $stats = [];

    /** @var list<array{name: string, role: string, quote: string, locale: string}> */
    public array $testimonials = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $content = CampaignContent::raw();
        $this->offerEnabled = (bool) $content['offer']['enabled'];
        $this->offerEndsOn = (string) $content['offer']['ends_on'];
        foreach (['ar', 'en'] as $locale) {
            $copy = is_array($content['offer'][$locale] ?? null) ? $content['offer'][$locale] : [];
            $this->offer[$locale] = [
                'badge' => (string) ($copy['badge'] ?? ''),
                'headline' => (string) ($copy['headline'] ?? ''),
                'note' => (string) ($copy['note'] ?? ''),
            ];
        }
        $this->ratingScore = (string) $content['rating']['score'];
        $this->ratingCount = (string) $content['rating']['count'];
        $this->ratingSource = (string) $content['rating']['source'];
        $this->stats = array_map(fn (array $s) => [
            'value' => (string) ($s['value'] ?? ''),
            'ar' => (string) ($s['ar'] ?? ''),
            'en' => (string) ($s['en'] ?? ''),
        ], $content['stats']);
        $this->testimonials = array_map(fn (array $t) => [
            'name' => (string) ($t['name'] ?? ''),
            'role' => (string) ($t['role'] ?? ''),
            'quote' => (string) ($t['quote'] ?? ''),
            'locale' => in_array($t['locale'] ?? 'ar', ['ar', 'en'], true) ? $t['locale'] : 'ar',
        ], $content['testimonials']);
    }

    /**
     * @return list<array{slug: string, name: string, url: string, leads: int}>
     */
    #[Computed]
    public function pages(): array
    {
        InterestRequestsTable::ensureExists();
        $counts = InterestRequest::query()
            ->whereIn('source', CampaignCatalog::slugs())
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('source, count(*) as total')
            ->groupBy('source')
            ->pluck('total', 'source');

        return array_map(fn (string $slug) => [
            'slug' => $slug,
            'name' => __("campaigns.{$slug}.admin_name"),
            'url' => route('campaigns.show', $slug),
            'leads' => (int) ($counts[$slug] ?? 0),
        ], CampaignCatalog::slugs());
    }

    #[Computed]
    public function offerLive(): bool
    {
        return CampaignContent::offer('ar') !== null || CampaignContent::offer('en') !== null;
    }

    public function addStat(): void
    {
        if (count($this->stats) < CampaignContent::MAX_STATS) {
            $this->stats[] = ['value' => '', 'ar' => '', 'en' => ''];
        }
    }

    public function removeStat(int $index): void
    {
        unset($this->stats[$index]);
        $this->stats = array_values($this->stats);
    }

    public function addTestimonial(): void
    {
        if (count($this->testimonials) < CampaignContent::MAX_TESTIMONIALS) {
            $this->testimonials[] = ['name' => '', 'role' => '', 'quote' => '', 'locale' => 'ar'];
        }
    }

    public function removeTestimonial(int $index): void
    {
        unset($this->testimonials[$index]);
        $this->testimonials = array_values($this->testimonials);
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->validate([
            'offerEndsOn' => ['nullable', 'date_format:Y-m-d'],
            'offer.ar.headline' => [Rule::requiredIf($this->offerEnabled && trim($this->offer['en']['headline'] ?? '') === ''), 'nullable', 'string', 'max:120'],
            'offer.*.badge' => ['nullable', 'string', 'max:40'],
            'offer.*.headline' => ['nullable', 'string', 'max:120'],
            'offer.*.note' => ['nullable', 'string', 'max:160'],
            'ratingScore' => ['nullable', 'numeric', 'min:1', 'max:5'],
            'ratingCount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'ratingSource' => ['nullable', 'required_with:ratingScore', 'string', 'max:40'],
            'stats' => ['array', 'max:'.CampaignContent::MAX_STATS],
            'stats.*.value' => ['required', 'string', 'max:20'],
            'stats.*.ar' => ['required', 'string', 'max:60'],
            'stats.*.en' => ['nullable', 'string', 'max:60'],
            'testimonials' => ['array', 'max:'.CampaignContent::MAX_TESTIMONIALS],
            'testimonials.*.name' => ['required', 'string', 'max:60'],
            'testimonials.*.role' => ['nullable', 'string', 'max:80'],
            'testimonials.*.quote' => ['required', 'string', 'max:400'],
            'testimonials.*.locale' => ['required', Rule::in(['ar', 'en'])],
        ]);

        $clean = fn (?string $value) => trim((string) $value);

        CampaignContent::save([
            'offer' => [
                'enabled' => $this->offerEnabled,
                'ends_on' => $clean($this->offerEndsOn),
                'ar' => array_map($clean, $this->offer['ar']),
                'en' => array_map($clean, $this->offer['en']),
            ],
            'rating' => [
                'score' => $clean($this->ratingScore),
                'count' => $clean($this->ratingCount),
                'source' => $clean($this->ratingSource),
            ],
            'stats' => array_map(fn (array $s) => array_map($clean, $s), $this->stats),
            'testimonials' => array_map(fn (array $t) => array_map($clean, $t), $this->testimonials),
        ]);

        unset($this->offerLive);
        Flux::toast(variant: 'success', text: __('campaigns.admin.saved'));
    }
}; ?>

<x-pages::admin.layout
    :heading="__('campaigns.admin.heading')"
    :subheading="__('campaigns.admin.subheading')"
    content-class="max-w-4xl"
>
    <form wire:submit="save" class="space-y-8">
        <div class="space-y-3">
            <flux:heading size="sm">{{ __('campaigns.admin.pages') }}</flux:heading>
            @foreach ($this->pages as $page)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-4" wire:key="page-{{ $page['slug'] }}">
                    <div class="min-w-0">
                        <flux:text class="font-medium">{{ $page['name'] }}</flux:text>
                        <flux:text class="mt-1 truncate text-sm text-muted-foreground" dir="ltr">{{ $page['url'] }}</flux:text>
                        <flux:text class="mt-1 text-xs text-muted-foreground">{{ __('campaigns.admin.ads_hint') }}</flux:text>
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:badge color="emerald" data-test="campaign-leads-{{ $page['slug'] }}">{{ __('campaigns.admin.leads_30') }}: {{ $page['leads'] }}</flux:badge>
                        <flux:button size="sm" variant="ghost" :href="route('admin.requests', ['source' => $page['slug']])" wire:navigate>{{ __('campaigns.admin.view_leads') }}</flux:button>
                        <flux:button size="sm" :href="$page['url']" target="_blank" icon-trailing="arrow-top-right-on-square">{{ __('campaigns.admin.open_page') }}</flux:button>
                    </div>
                </div>
            @endforeach
        </div>

        <flux:separator variant="subtle" />

        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="sm">{{ __('campaigns.admin.offer') }}</flux:heading>
                <flux:badge size="sm" :color="$this->offerLive ? 'emerald' : 'zinc'">{{ $this->offerLive ? __('campaigns.admin.offer_live') : __('campaigns.admin.offer_hidden') }}</flux:badge>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-4">
                <flux:text class="font-medium">{{ __('campaigns.admin.offer_enabled') }}</flux:text>
                <flux:switch wire:model="offerEnabled" data-test="campaign-offer-enabled" />
            </div>
            <flux:input type="date" wire:model="offerEndsOn" :label="__('campaigns.admin.offer_ends_on')" :description="__('campaigns.admin.offer_ends_hint')" class="max-w-xs" />
            <div class="grid gap-4 md:grid-cols-2">
                @foreach (['ar' => __('campaigns.admin.arabic'), 'en' => __('campaigns.admin.english')] as $locale => $language)
                    <div class="space-y-3 rounded-lg border border-border p-4" wire:key="offer-{{ $locale }}">
                        <flux:text class="font-medium">{{ $language }}</flux:text>
                        <flux:input wire:model="offer.{{ $locale }}.badge" :label="__('campaigns.admin.offer_badge')" :placeholder="__('campaigns.admin.offer_badge_placeholder')" :dir="$locale === 'ar' ? 'rtl' : 'ltr'" />
                        <flux:input wire:model="offer.{{ $locale }}.headline" :label="__('campaigns.admin.offer_headline')" :placeholder="__('campaigns.admin.offer_headline_placeholder')" :dir="$locale === 'ar' ? 'rtl' : 'ltr'" />
                        <flux:input wire:model="offer.{{ $locale }}.note" :label="__('campaigns.admin.offer_note')" :placeholder="__('campaigns.admin.offer_note_placeholder')" :dir="$locale === 'ar' ? 'rtl' : 'ltr'" />
                    </div>
                @endforeach
            </div>
        </div>

        <flux:separator variant="subtle" />

        <div class="space-y-4">
            <flux:heading size="sm">{{ __('campaigns.admin.rating') }}</flux:heading>
            <flux:text class="text-sm text-muted-foreground">{{ __('campaigns.admin.rating_hint') }}</flux:text>
            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="ratingScore" inputmode="decimal" :label="__('campaigns.admin.rating_score')" placeholder="4.8" />
                <flux:input wire:model="ratingCount" inputmode="numeric" :label="__('campaigns.admin.rating_count')" placeholder="120" />
                <flux:input wire:model="ratingSource" :label="__('campaigns.admin.rating_source')" placeholder="Google" />
            </div>
        </div>

        <flux:separator variant="subtle" />

        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <flux:heading size="sm">{{ __('campaigns.admin.stats') }}</flux:heading>
                    <flux:text class="mt-1 text-sm text-muted-foreground">{{ __('campaigns.admin.stats_hint') }}</flux:text>
                </div>
                @if (count($stats) < \App\Support\Marketing\CampaignContent::MAX_STATS)
                    <flux:button size="sm" icon="plus" wire:click="addStat" data-test="campaign-add-stat">{{ __('campaigns.admin.add_stat') }}</flux:button>
                @endif
            </div>
            @forelse ($stats as $i => $stat)
                <div class="grid items-end gap-3 rounded-lg border border-border p-4 sm:grid-cols-[8rem_1fr_1fr_auto]" wire:key="stat-{{ $i }}">
                    <flux:input wire:model="stats.{{ $i }}.value" :label="__('campaigns.admin.stat_value')" placeholder="+1,200" dir="ltr" />
                    <flux:input wire:model="stats.{{ $i }}.ar" :label="__('campaigns.admin.stat_label_ar')" dir="rtl" />
                    <flux:input wire:model="stats.{{ $i }}.en" :label="__('campaigns.admin.stat_label_en')" dir="ltr" />
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeStat({{ $i }})" :aria-label="__('campaigns.admin.remove')" />
                </div>
            @empty
                <flux:text class="text-sm text-muted-foreground">{{ __('campaigns.admin.empty_section') }}</flux:text>
            @endforelse
        </div>

        <flux:separator variant="subtle" />

        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <flux:heading size="sm">{{ __('campaigns.admin.testimonials') }}</flux:heading>
                    <flux:text class="mt-1 text-sm text-muted-foreground">{{ __('campaigns.admin.testimonials_hint') }}</flux:text>
                </div>
                @if (count($testimonials) < \App\Support\Marketing\CampaignContent::MAX_TESTIMONIALS)
                    <flux:button size="sm" icon="plus" wire:click="addTestimonial" data-test="campaign-add-testimonial">{{ __('campaigns.admin.add_testimonial') }}</flux:button>
                @endif
            </div>
            @forelse ($testimonials as $i => $testimonial)
                <div class="space-y-3 rounded-lg border border-border p-4" wire:key="testimonial-{{ $i }}">
                    <div class="grid gap-3 sm:grid-cols-[1fr_1fr_8rem_auto] sm:items-end">
                        <flux:input wire:model="testimonials.{{ $i }}.name" :label="__('campaigns.admin.testimonial_name')" />
                        <flux:input wire:model="testimonials.{{ $i }}.role" :label="__('campaigns.admin.testimonial_role')" />
                        <flux:select wire:model="testimonials.{{ $i }}.locale" :label="__('campaigns.admin.testimonial_locale')">
                            <flux:select.option value="ar">{{ __('campaigns.admin.arabic') }}</flux:select.option>
                            <flux:select.option value="en">{{ __('campaigns.admin.english') }}</flux:select.option>
                        </flux:select>
                        <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeTestimonial({{ $i }})" :aria-label="__('campaigns.admin.remove')" />
                    </div>
                    <flux:textarea wire:model="testimonials.{{ $i }}.quote" :label="__('campaigns.admin.testimonial_quote')" rows="2" />
                </div>
            @empty
                <flux:text class="text-sm text-muted-foreground">{{ __('campaigns.admin.empty_section') }}</flux:text>
            @endforelse
        </div>

        <div class="flex justify-end">
            <flux:button type="submit" variant="primary" data-test="campaign-save">{{ __('campaigns.admin.save') }}</flux:button>
        </div>
    </form>
</x-pages::admin.layout>
