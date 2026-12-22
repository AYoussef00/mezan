<?php

use App\Support\Marketing\AboutPageContent;
use App\Support\Marketing\ClientLogos;
use Flux\Flux;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Site management')] class extends Component {
    use WithFileUploads;

    public string $contentLocale = 'ar';

    /** @var array{title: array{ar: string, en: string}, description: array{ar: string, en: string}} */
    public array $seo = [
        'title' => ['ar' => '', 'en' => ''],
        'description' => ['ar' => '', 'en' => ''],
    ];

    /** @var array<string, array{ar: string, en: string}> */
    public array $copy = [];

    public string $contactEmail = '';

    public string $contactPhone = '';

    /**
     * @var array{
     *     photo: string,
     *     name: array{ar: string, en: string},
     *     role: array{ar: string, en: string},
     *     eyebrow: array{ar: string, en: string},
     *     headline: array{ar: string, en: string},
     *     message: array{ar: string, en: string}
     * }
     */
    public array $ceo = [
        'photo' => '',
        'name' => ['ar' => '', 'en' => ''],
        'role' => ['ar' => '', 'en' => ''],
        'eyebrow' => ['ar' => '', 'en' => ''],
        'headline' => ['ar' => '', 'en' => ''],
        'message' => ['ar' => '', 'en' => ''],
    ];

    /** @var array{hero_photo: string} */
    public array $media = [
        'hero_photo' => '',
    ];

    public ?TemporaryUploadedFile $ceoPhoto = null;

    public ?TemporaryUploadedFile $heroPhoto = null;

    /** @var list<string> */
    public array $clientLogos = [];

    /** @var list<TemporaryUploadedFile> */
    public array $clientLogoUploads = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->fillFromStore();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->validate([
            'seo.title.ar' => ['required', 'string', 'max:70'],
            'seo.title.en' => ['required', 'string', 'max:70'],
            'seo.description.ar' => ['required', 'string', 'max:180'],
            'seo.description.en' => ['required', 'string', 'max:180'],
            'contactEmail' => ['required', 'email', 'max:120'],
            'contactPhone' => ['required', 'string', 'max:40'],
            'copy.h1.ar' => ['required', 'string', 'max:180'],
            'copy.lede.ar' => ['required', 'string', 'max:600'],
            'ceo.name.ar' => ['required', 'string', 'max:80'],
            'ceo.role.ar' => ['required', 'string', 'max:80'],
            'ceo.headline.ar' => ['required', 'string', 'max:240'],
            'ceo.message.ar' => ['required', 'string', 'max:3000'],
            'ceoPhoto' => ['nullable', 'image', 'max:4096'],
            'heroPhoto' => ['nullable', 'image', 'max:4096'],
        ]);

        $ceoPhotoPath = (string) ($this->ceo['photo'] ?? '');
        if ($this->ceoPhoto instanceof TemporaryUploadedFile) {
            $ceoPhotoPath = $this->storePhoto($this->ceoPhoto, $ceoPhotoPath);
        }

        $heroPhotoPath = (string) ($this->media['hero_photo'] ?? '');
        if ($this->heroPhoto instanceof TemporaryUploadedFile) {
            $heroPhotoPath = $this->storePhoto($this->heroPhoto, $heroPhotoPath);
        }

        AboutPageContent::save([
            'seo' => $this->seo,
            'copy' => $this->copy,
            'contact' => [
                'email' => $this->contactEmail,
                'phone' => $this->contactPhone,
            ],
            'ceo' => [
                'photo' => $ceoPhotoPath,
                'name' => [
                    'ar' => trim((string) ($this->ceo['name']['ar'] ?? '')),
                    'en' => trim((string) ($this->ceo['name']['en'] ?? '')),
                ],
                'role' => [
                    'ar' => trim((string) ($this->ceo['role']['ar'] ?? '')),
                    'en' => trim((string) ($this->ceo['role']['en'] ?? '')),
                ],
                'eyebrow' => [
                    'ar' => trim((string) ($this->ceo['eyebrow']['ar'] ?? '')),
                    'en' => trim((string) ($this->ceo['eyebrow']['en'] ?? '')),
                ],
                'headline' => [
                    'ar' => trim((string) ($this->ceo['headline']['ar'] ?? '')),
                    'en' => trim((string) ($this->ceo['headline']['en'] ?? '')),
                ],
                'message' => [
                    'ar' => trim((string) ($this->ceo['message']['ar'] ?? '')),
                    'en' => trim((string) ($this->ceo['message']['en'] ?? '')),
                ],
            ],
            'media' => [
                'hero_photo' => $heroPhotoPath,
            ],
        ]);

        $this->ceoPhoto = null;
        $this->heroPhoto = null;
        $this->fillFromStore();

        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    public function removeHeroPhoto(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $previous = (string) ($this->media['hero_photo'] ?? '');
        if (AboutPageContent::isUploadedPhoto($previous)) {
            $old = public_path($previous);
            if (is_file($old)) {
                File::delete($old);
            }
        }

        $this->media['hero_photo'] = '';
        $this->heroPhoto = null;
    }

    public function updatedClientLogoUploads(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->validate([
            'clientLogoUploads.*' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:2048'],
        ]);

        foreach ($this->clientLogoUploads as $upload) {
            if ($upload instanceof TemporaryUploadedFile) {
                $this->clientLogos[] = ClientLogos::store($upload);
            }
        }

        ClientLogos::save($this->clientLogos);
        $this->clientLogoUploads = [];
        $this->clientLogos = ClientLogos::all();

        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    public function removeClientLogo(int $index): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        if (! isset($this->clientLogos[$index])) {
            return;
        }

        ClientLogos::delete($this->clientLogos[$index]);
        unset($this->clientLogos[$index]);
        $this->clientLogos = array_values($this->clientLogos);
        ClientLogos::save($this->clientLogos);

        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    /**
     * @return list<array{heading: string, fields: list<array{key: string, label: string, type: string}>}>
     */
    public function sections(): array
    {
        $numbered = function (string $prefix, int $count, string $titleLabel, string $bodyLabel): array {
            $fields = [];
            foreach (range(1, $count) as $n) {
                $fields[] = ['key' => $prefix.'_'.$n.'_title', 'label' => __($titleLabel, ['number' => $n]), 'type' => 'input'];
                $fields[] = ['key' => $prefix.'_'.$n.'_body', 'label' => __($bodyLabel, ['number' => $n]), 'type' => 'textarea'];
            }

            return $fields;
        };

        return [
            [
                'heading' => __('Hero'),
                'fields' => [
                    ['key' => 'eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'h1', 'label' => __('Headline'), 'type' => 'input'],
                    ['key' => 'lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ['key' => 'hero_primary', 'label' => __('Primary button'), 'type' => 'input'],
                    ['key' => 'hero_secondary', 'label' => __('Secondary button'), 'type' => 'input'],
                    ['key' => 'hero_statement_title', 'label' => __('Brand statement'), 'type' => 'input'],
                    ['key' => 'hero_statement_body', 'label' => __('Brand statement body'), 'type' => 'textarea'],
                ],
            ],
            [
                'heading' => __('Who we are'),
                'fields' => [
                    ['key' => 'who_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'who_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'who_body_1', 'label' => __('Paragraph 1'), 'type' => 'textarea'],
                    ['key' => 'who_body_2', 'label' => __('Paragraph 2'), 'type' => 'textarea'],
                    ['key' => 'stat_market_label', 'label' => __('Market label'), 'type' => 'input'],
                    ['key' => 'stat_market_value', 'label' => __('Market value'), 'type' => 'input'],
                    ['key' => 'stat_base_label', 'label' => __('Base label'), 'type' => 'input'],
                    ['key' => 'stat_base_value', 'label' => __('Base value'), 'type' => 'input'],
                    ['key' => 'stat_product_label', 'label' => __('Product label'), 'type' => 'input'],
                    ['key' => 'stat_product_value', 'label' => __('Product value'), 'type' => 'input'],
                    ['key' => 'stat_focus_label', 'label' => __('Focus label'), 'type' => 'input'],
                    ['key' => 'stat_focus_value', 'label' => __('Focus value'), 'type' => 'input'],
                ],
            ],
            [
                'heading' => __('Story'),
                'fields' => [
                    ['key' => 'story_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'story_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'story_p1', 'label' => __('Paragraph 1'), 'type' => 'textarea'],
                    ['key' => 'story_p2', 'label' => __('Paragraph 2'), 'type' => 'textarea'],
                    ['key' => 'story_p3', 'label' => __('Paragraph 3'), 'type' => 'textarea'],
                ],
            ],
            [
                'heading' => __('Mission and vision'),
                'fields' => [
                    ['key' => 'mission_eyebrow', 'label' => __('Mission eyebrow'), 'type' => 'input'],
                    ['key' => 'mission_title', 'label' => __('Mission title'), 'type' => 'input'],
                    ['key' => 'mission_body', 'label' => __('Mission body'), 'type' => 'textarea'],
                    ['key' => 'vision_eyebrow', 'label' => __('Vision eyebrow'), 'type' => 'input'],
                    ['key' => 'vision_title', 'label' => __('Vision title'), 'type' => 'input'],
                    ['key' => 'vision_body', 'label' => __('Vision body'), 'type' => 'textarea'],
                ],
            ],
            [
                'heading' => __('Philosophy'),
                'fields' => [
                    ['key' => 'philosophy_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'philosophy_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'philosophy_lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ...$numbered('philosophy', 3, 'Principle :number title', 'Principle :number body'),
                ],
            ],
            [
                'heading' => __('Values'),
                'fields' => [
                    ['key' => 'values_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'values_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'values_lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ...$numbered('value', 4, 'Value :number title', 'Value :number body'),
                ],
            ],
            [
                'heading' => __('Commitment'),
                'fields' => [
                    ['key' => 'commitment_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'commitment_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'commitment_lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ...$numbered('commitment', 4, 'Commitment :number title', 'Commitment :number body'),
                ],
            ],
            [
                'heading' => __('Closing invitation'),
                'fields' => [
                    ['key' => 'closing_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'closing_body', 'label' => __('Body'), 'type' => 'textarea'],
                    ['key' => 'closing_primary', 'label' => __('Primary button'), 'type' => 'input'],
                    ['key' => 'closing_secondary', 'label' => __('Secondary button'), 'type' => 'input'],
                    ['key' => 'contact_eyebrow', 'label' => __('Contact heading'), 'type' => 'input'],
                    ['key' => 'contact_address', 'label' => __('Address'), 'type' => 'input'],
                    ['key' => 'contact_hours', 'label' => __('Hours'), 'type' => 'input'],
                ],
            ],
        ];
    }

    private function fillFromStore(): void
    {
        $content = AboutPageContent::get();
        $this->seo = $content['seo'];
        $this->copy = $content['copy'];
        $this->contactEmail = $content['contact']['email'];
        $this->contactPhone = $content['contact']['phone'];
        $this->ceo = $content['ceo'];
        $this->media = $content['media'];
        $this->clientLogos = ClientLogos::all();
    }

    private function storePhoto(TemporaryUploadedFile $upload, string $previous): string
    {
        $directory = public_path('marketing/about');
        File::ensureDirectoryExists($directory);

        $extension = strtolower($upload->getClientOriginalExtension() ?: 'jpg');
        $filename = 'upload-'.AboutPageContent::newUploadId().'.'.$extension;
        File::copy($upload->getRealPath(), $directory.DIRECTORY_SEPARATOR.$filename);

        if (AboutPageContent::isUploadedPhoto($previous)) {
            $old = public_path($previous);
            if (is_file($old)) {
                File::delete($old);
            }
        }

        return 'marketing/about/'.$filename;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Site management') }}</flux:heading>

    <x-pages::settings.layout
        :heading="__('Site management')"
        :subheading="__('Edit the public About page, CEO message, photos, and contact details')"
        contentClass="max-w-5xl"
    >
        <form wire:submit="save" class="my-6 space-y-8">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex gap-2">
                    <flux:button type="button" size="sm" :variant="$contentLocale === 'ar' ? 'primary' : 'ghost'" wire:click="$set('contentLocale', 'ar')">{{ __('Arabic content') }}</flux:button>
                    <flux:button type="button" size="sm" :variant="$contentLocale === 'en' ? 'primary' : 'ghost'" wire:click="$set('contentLocale', 'en')">{{ __('English content') }}</flux:button>
                </div>
                <flux:button href="{{ route('marketing.about', ['lang' => $contentLocale]) }}" target="_blank" variant="ghost" size="sm">
                    {{ __('View About page') }}
                </flux:button>
            </div>

            {{-- Client company logos --}}
            <div class="space-y-4 rounded-xl border border-border p-5" data-test="client-logos-editor">
                <flux:heading size="sm">{{ __('Client company logos') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">{{ __('Upload client company logos to display in the scrolling strip under the homepage hero.') }}</flux:text>

                <flux:input
                    type="file"
                    wire:model="clientLogoUploads"
                    accept="image/png,image/jpeg,image/webp,image/svg+xml"
                    multiple
                    :label="__('Upload logos')"
                    :description="__('PNG, JPG, WebP, or SVG up to 2 MB each.')"
                />

                @if (count($clientLogos) > 0)
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5">
                        @foreach ($clientLogos as $index => $logoPath)
                            <div
                                wire:key="client-logo-{{ $index }}-{{ md5($logoPath) }}"
                                class="group relative flex h-24 items-center justify-center rounded-xl border border-border bg-white p-3"
                            >
                                <img
                                    src="{{ asset($logoPath) }}"
                                    alt=""
                                    class="max-h-14 max-w-full object-contain"
                                >
                                <button
                                    type="button"
                                    wire:click="removeClientLogo({{ $index }})"
                                    class="absolute end-1.5 top-1.5 inline-flex size-6 items-center justify-center rounded-full bg-red-600 text-xs font-bold text-white opacity-90 transition hover:opacity-100"
                                    title="{{ __('Remove') }}"
                                    aria-label="{{ __('Remove') }}"
                                >&times;</button>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="space-y-4 rounded-xl border border-border p-5">
                <flux:heading size="sm">{{ __('About page') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">{{ __('These fields control the public About page in Arabic and English.') }}</flux:text>

                <flux:input wire:model="seo.title.{{ $contentLocale }}" :label="__('Search title')" />
                <flux:textarea wire:model="seo.description.{{ $contentLocale }}" :label="__('Search description')" rows="3" />
            </div>

            {{-- CEO Photo & Message --}}
            <div class="space-y-5 rounded-xl border border-border p-5" data-test="ceo-editor">
                <flux:heading size="sm">{{ __('CEO photo & message') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">{{ __('Upload the CEO portrait and edit their message shown on the About page.') }}</flux:text>

                <div class="flex flex-wrap items-center gap-4">
                    <img
                        src="{{ $ceoPhoto ? $ceoPhoto->temporaryUrl() : \App\Support\Marketing\AboutPageContent::photoUrl($ceo['photo']) }}"
                        alt=""
                        class="size-24 rounded-2xl border border-border object-cover object-top"
                    >
                    <div class="min-w-0 flex-1">
                        <flux:input type="file" wire:model="ceoPhoto" accept="image/*" :label="__('CEO photo')" :description="__('PNG or JPG up to 4 MB.')" />
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input wire:model="ceo.name.ar" :label="__('Name in Arabic')" />
                    <flux:input wire:model="ceo.name.en" :label="__('Name in English')" />
                    <flux:input wire:model="ceo.role.ar" :label="__('Role in Arabic')" />
                    <flux:input wire:model="ceo.role.en" :label="__('Role in English')" />
                </div>

                <flux:input wire:model="ceo.eyebrow.{{ $contentLocale }}" :label="__('Eyebrow')" />
                <flux:input wire:model="ceo.headline.{{ $contentLocale }}" :label="__('CEO quote headline')" />
                <flux:textarea wire:model="ceo.message.{{ $contentLocale }}" :label="__('CEO message')" rows="6" />
            </div>

            {{-- Page Images --}}
            <div class="space-y-4 rounded-xl border border-border p-5" data-test="page-images-editor">
                <flux:heading size="sm">{{ __('Page images') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">{{ __('Optional image shown above the brand statement at the top of the About page.') }}</flux:text>

                @if ($heroPhoto || $media['hero_photo'] !== '')
                    <div class="flex flex-wrap items-start gap-4">
                        <img
                            src="{{ $heroPhoto ? $heroPhoto->temporaryUrl() : \App\Support\Marketing\AboutPageContent::photoUrl($media['hero_photo']) }}"
                            alt=""
                            class="h-28 w-44 rounded-xl border border-border object-cover"
                        >
                        <flux:button type="button" size="sm" variant="danger" wire:click="removeHeroPhoto">{{ __('Remove') }}</flux:button>
                    </div>
                @endif

                <flux:input type="file" wire:model="heroPhoto" accept="image/*" :label="__('Hero image')" :description="__('PNG or JPG up to 4 MB.')" />
            </div>

            @foreach ($this->sections() as $section)
                <div class="space-y-4 rounded-xl border border-border p-5" wire:key="section-{{ $section['heading'] }}">
                    <flux:heading size="sm">{{ $section['heading'] }}</flux:heading>
                    @foreach ($section['fields'] as $field)
                        @if ($field['type'] === 'textarea')
                            <flux:textarea wire:model="copy.{{ $field['key'] }}.{{ $contentLocale }}" :label="$field['label']" rows="3" />
                        @else
                            <flux:input wire:model="copy.{{ $field['key'] }}.{{ $contentLocale }}" :label="$field['label']" />
                        @endif
                    @endforeach
                </div>
            @endforeach

            <div class="space-y-4 rounded-xl border border-border p-5">
                <flux:heading size="sm">{{ __('Contact details') }}</flux:heading>
                <flux:input wire:model="contactEmail" :label="__('Email')" type="email" />
                <flux:input wire:model="contactPhone" :label="__('Phone')" />
            </div>

            <div class="flex justify-end">
                <flux:button type="submit" variant="primary" data-test="save-site-management">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </x-pages::settings.layout>
</section>
