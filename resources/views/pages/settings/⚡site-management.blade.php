<?php

use App\Support\Marketing\AboutPageContent;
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

    /** @var list<array{id: string, photo: string, name: array{ar: string, en: string}, role: array{ar: string, en: string}, focus: array{ar: string, en: string}}> */
    public array $team = [];

    /** @var array<string, TemporaryUploadedFile|null> */
    public array $photos = [];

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
            'team' => ['array', 'min:1'],
            'team.*.name.ar' => ['required', 'string', 'max:80'],
            'team.*.role.ar' => ['required', 'string', 'max:80'],
            'photos.*' => ['nullable', 'image', 'max:2048'],
        ]);

        $team = [];
        foreach ($this->team as $member) {
            $id = (string) $member['id'];
            $photo = (string) ($member['photo'] ?? '');
            $upload = $this->photos[$id] ?? null;

            if ($upload instanceof TemporaryUploadedFile) {
                $photo = $this->storePhoto($upload, $photo);
            }

            $team[] = [
                'id' => $id,
                'photo' => $photo,
                'name' => [
                    'ar' => trim((string) ($member['name']['ar'] ?? '')),
                    'en' => trim((string) ($member['name']['en'] ?? '')),
                ],
                'role' => [
                    'ar' => trim((string) ($member['role']['ar'] ?? '')),
                    'en' => trim((string) ($member['role']['en'] ?? '')),
                ],
                'focus' => [
                    'ar' => trim((string) ($member['focus']['ar'] ?? '')),
                    'en' => trim((string) ($member['focus']['en'] ?? '')),
                ],
            ];
        }

        AboutPageContent::save([
            'seo' => $this->seo,
            'copy' => $this->copy,
            'contact' => [
                'email' => $this->contactEmail,
                'phone' => $this->contactPhone,
            ],
            'team' => $team,
        ]);

        $this->photos = [];
        $this->fillFromStore();

        Flux::toast(variant: 'success', text: __('Saved.'));
    }

    public function addMember(): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->team[] = [
            'id' => AboutPageContent::newMemberId(),
            'photo' => '',
            'name' => ['ar' => '', 'en' => ''],
            'role' => ['ar' => '', 'en' => ''],
            'focus' => ['ar' => '', 'en' => ''],
        ];
    }

    public function removeMember(string $id): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $this->team = array_values(array_filter(
            $this->team,
            fn (array $member): bool => $member['id'] !== $id,
        ));
        unset($this->photos[$id]);
    }

    public function moveMember(string $id, int $direction): void
    {
        abort_unless(auth()->user()?->site_admin, 404);

        $index = collect($this->team)->search(fn (array $member): bool => $member['id'] === $id);
        if ($index === false) {
            return;
        }

        $target = $index + $direction;
        if ($target < 0 || $target >= count($this->team)) {
            return;
        }

        $member = $this->team[$index];
        $this->team[$index] = $this->team[$target];
        $this->team[$target] = $member;
        $this->team = array_values($this->team);
    }

    /**
     * @return list<array{heading: string, fields: list<array{key: string, label: string, type: string}>}>
     */
    public function sections(): array
    {
        return [
            [
                'heading' => __('Hero'),
                'fields' => [
                    ['key' => 'eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'h1', 'label' => __('Headline'), 'type' => 'input'],
                    ['key' => 'lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ['key' => 'meet_team', 'label' => __('Team button'), 'type' => 'input'],
                ],
            ],
            [
                'heading' => __('Snapshot'),
                'fields' => [
                    ['key' => 'snapshot_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'snapshot_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'snapshot_body', 'label' => __('Body'), 'type' => 'textarea'],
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
                    ['key' => 'mission_title', 'label' => __('Mission title'), 'type' => 'input'],
                    ['key' => 'mission_body', 'label' => __('Mission body'), 'type' => 'textarea'],
                    ['key' => 'vision_title', 'label' => __('Vision title'), 'type' => 'input'],
                    ['key' => 'vision_body', 'label' => __('Vision body'), 'type' => 'textarea'],
                ],
            ],
            [
                'heading' => __('Values'),
                'fields' => [
                    ['key' => 'values_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'values_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'values_lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ['key' => 'value_clarity_title', 'label' => __('Clarity title'), 'type' => 'input'],
                    ['key' => 'value_clarity_body', 'label' => __('Clarity body'), 'type' => 'textarea'],
                    ['key' => 'value_trust_title', 'label' => __('Trust title'), 'type' => 'input'],
                    ['key' => 'value_trust_body', 'label' => __('Trust body'), 'type' => 'textarea'],
                    ['key' => 'value_local_title', 'label' => __('Local title'), 'type' => 'input'],
                    ['key' => 'value_local_body', 'label' => __('Local body'), 'type' => 'textarea'],
                    ['key' => 'value_care_title', 'label' => __('Care title'), 'type' => 'input'],
                    ['key' => 'value_care_body', 'label' => __('Care body'), 'type' => 'textarea'],
                ],
            ],
            [
                'heading' => __('Team section'),
                'fields' => [
                    ['key' => 'team_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'team_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'team_lede', 'label' => __('Intro'), 'type' => 'textarea'],
                    ['key' => 'team_count', 'label' => __('Team count label'), 'type' => 'input'],
                    ['key' => 'team_photo_alt', 'label' => __('Photo alt text'), 'type' => 'input'],
                ],
            ],
            [
                'heading' => __('How we work'),
                'fields' => [
                    ['key' => 'work_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'work_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'work_body', 'label' => __('Body'), 'type' => 'textarea'],
                    ['key' => 'work_point_1', 'label' => __('Point 1'), 'type' => 'input'],
                    ['key' => 'work_point_2', 'label' => __('Point 2'), 'type' => 'input'],
                    ['key' => 'work_point_3', 'label' => __('Point 3'), 'type' => 'input'],
                ],
            ],
            [
                'heading' => __('Contact block'),
                'fields' => [
                    ['key' => 'contact_eyebrow', 'label' => __('Eyebrow'), 'type' => 'input'],
                    ['key' => 'contact_title', 'label' => __('Title'), 'type' => 'input'],
                    ['key' => 'contact_body', 'label' => __('Body'), 'type' => 'textarea'],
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
        $this->team = $content['team'];
    }

    private function storePhoto(TemporaryUploadedFile $upload, string $previous): string
    {
        $directory = public_path('marketing/team');
        File::ensureDirectoryExists($directory);

        $extension = strtolower($upload->getClientOriginalExtension() ?: 'jpg');
        $filename = 'upload-'.AboutPageContent::newMemberId().'.'.$extension;
        File::copy($upload->getRealPath(), $directory.DIRECTORY_SEPARATOR.$filename);

        if (AboutPageContent::isUploadedPhoto($previous)) {
            $old = public_path($previous);
            if (is_file($old)) {
                File::delete($old);
            }
        }

        return 'marketing/team/'.$filename;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Site management') }}</flux:heading>

    <x-pages::settings.layout
        :heading="__('Site management')"
        :subheading="__('Edit the public About page, team, and contact details')"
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

            <div class="space-y-4 rounded-xl border border-border p-5">
                <flux:heading size="sm">{{ __('About page') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">{{ __('These fields control the public About page in Arabic and English.') }}</flux:text>

                <flux:input wire:model="seo.title.{{ $contentLocale }}" :label="__('Search title')" />
                <flux:textarea wire:model="seo.description.{{ $contentLocale }}" :label="__('Search description')" rows="3" />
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

            <div class="space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <flux:heading size="sm">{{ __('Team members') }}</flux:heading>
                    <flux:button type="button" size="sm" wire:click="addMember" data-test="add-team-member">{{ __('Add member') }}</flux:button>
                </div>

                @foreach ($team as $index => $member)
                    <div class="space-y-4 rounded-xl border border-border p-5" wire:key="member-{{ $member['id'] }}" data-test="team-member-editor">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <img
                                    src="{{ \App\Support\Marketing\AboutPageContent::photoUrl($member['photo']) }}"
                                    alt=""
                                    class="size-16 rounded-xl object-cover"
                                >
                                <div>
                                    <flux:text class="font-medium">{{ $member['name'][$contentLocale] ?: $member['name']['ar'] ?: __('New member') }}</flux:text>
                                    <flux:text class="text-sm text-muted-foreground">{{ $member['role'][$contentLocale] ?: $member['role']['ar'] }}</flux:text>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <flux:button type="button" size="sm" variant="ghost" wire:click="moveMember('{{ $member['id'] }}', -1)">{{ __('Move up') }}</flux:button>
                                <flux:button type="button" size="sm" variant="ghost" wire:click="moveMember('{{ $member['id'] }}', 1)">{{ __('Move down') }}</flux:button>
                                <flux:button type="button" size="sm" variant="danger" wire:click="removeMember('{{ $member['id'] }}')">{{ __('Remove') }}</flux:button>
                            </div>
                        </div>

                        <flux:input type="file" wire:model="photos.{{ $member['id'] }}" accept="image/*" :label="__('Photo')" :description="__('PNG or JPG up to 2 MB.')" />

                        <div class="grid gap-4 md:grid-cols-2">
                            <flux:input wire:model="team.{{ $index }}.name.ar" :label="__('Name in Arabic')" />
                            <flux:input wire:model="team.{{ $index }}.name.en" :label="__('Name in English')" />
                            <flux:input wire:model="team.{{ $index }}.role.ar" :label="__('Role in Arabic')" />
                            <flux:input wire:model="team.{{ $index }}.role.en" :label="__('Role in English')" />
                        </div>
                        <flux:textarea wire:model="team.{{ $index }}.focus.ar" :label="__('Focus in Arabic')" rows="2" />
                        <flux:textarea wire:model="team.{{ $index }}.focus.en" :label="__('Focus in English')" rows="2" />
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end">
                <flux:button type="submit" variant="primary" data-test="save-site-management">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </x-pages::settings.layout>
</section>
