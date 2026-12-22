<?php

use App\Livewire\Concerns\GuidesOrganizationSetup;
use App\Models\Company;
use App\Support\Assistant\PlatformAssistant;
use App\Support\SiteSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    use GuidesOrganizationSetup;

    public bool $open = false;

    public string $draft = '';

    #[Locked]
    public bool $awaitingReply = false;

    #[Locked]
    public ?string $screen = null;

    #[Locked]
    public ?int $workspaceId = null;

    #[Locked]
    public string $accessKey = '';

    /** @var list<array{role: string, content: string, at?: string}> */
    #[Locked]
    public array $messages = [];

    public function mount(): void
    {
        $this->screen = request()->route()?->getName();
        $this->workspaceId = app()->bound('current_company')
            ? app('current_company')->id
            : Auth::user()?->current_company_id;
        $this->accessKey = $this->workspaceAccess();
        $this->loadSetup();
        $this->registeredSlug = session()->pull($this->sessionKey().'.registered');
        $this->open = $this->open || $this->registeredSlug !== null;
        // Older unscoped chat history cannot reliably be attributed to a company.
        session()->forget('platform-assistant.messages.'.$this->assistantUser);
        foreach (array_keys(session('platform-assistant.'.$this->assistantUser, [])) as $version) {
            if ((int) $version < $this->generation) {
                session()->forget('platform-assistant.'.$this->assistantUser.'.'.$version);
            }
        }
        $stored = session($this->threadKey().'.messages', []);
        if ($this->registeredSlug && $this->workspace()?->slug === $this->registeredSlug) {
            $stored = [$this->entry('assistant', session()->pull($this->sessionKey().'.success'))];
            session([$this->threadKey().'.messages' => $stored]);
        }
        $this->messages = is_array($stored) ? array_values($stored) : [];

        $dirty = false;

        foreach ($this->messages as $index => $message) {
            if (! isset($message['at']) || $message['at'] === '') {
                $this->messages[$index]['at'] = $this->stamp();
                $dirty = true;
            }
        }

        if ($this->messages === []) {
            $this->messages = [$this->entry('assistant', $this->welcome())];
            $dirty = true;
        }

        if ($dirty) {
            $this->remember();
        }
    }

    public function toggle(): void
    {
        $this->open = ! $this->open;
    }

    public function close(): void
    {
        $this->open = false;
    }

    public function clear(): void
    {
        $this->registeredSlug = null;
        $this->awaitingReply = false;
        $this->draft = '';
        $this->messages = [$this->entry('assistant', $this->welcome())];
        $this->remember();
        $this->open = true;
    }

    public function send(string $message = ''): void
    {
        $user = Auth::user();

        if ($user === null || ! $user->assistant_enabled) {
            return;
        }

        $message = trim($message !== '' ? $message : $this->draft);

        if ($message === '' || $this->awaitingReply) {
            return;
        }

        if (mb_strlen($message) > 1000) {
            return;
        }

        if ($this->guiding) {
            $this->discussSetup($message);

            return;
        }

        $key = 'platform-assistant:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 20)) {
            $this->messages[] = $this->entry(
                'assistant',
                app()->getLocale() === 'ar'
                    ? 'وصلت للحد اللحظي. جرّب مرة ثانية بعد دقيقة.'
                    : 'You have reached the short limit. Try again in a minute.',
            );
            $this->draft = '';
            $this->remember();

            return;
        }

        RateLimiter::hit($key, 60);

        $this->messages[] = $this->entry('user', $message);
        $this->messages = array_slice($this->messages, -30);
        $this->draft = '';
        $this->awaitingReply = true;
        $this->remember();
        $this->open = true;
    }

    public function reply(PlatformAssistant $assistant): void
    {
        $user = Auth::user();

        if ($user === null || ! $user->assistant_enabled || ! $this->awaitingReply || $this->guiding) {
            return;
        }

        $this->awaitingReply = false;

        $last = $this->messages[array_key_last($this->messages)] ?? null;

        if (! is_array($last) || ($last['role'] ?? '') !== 'user') {
            return;
        }

        $history = array_slice($this->messages, 0, -1);
        $started = microtime(true);
        $answer = $assistant->reply(
            (string) $last['content'],
            $history,
            (string) ($user->locale ?: app()->getLocale()),
            $this->workspace(),
            $user,
            $this->screen,
        );
        $wait = max(0, ((int) config('assistant.min_reply_ms', 1100)) / 1000 - (microtime(true) - $started));
        if ($wait > 0) {
            usleep((int) round($wait * 1_000_000));
        }

        $this->messages[] = $this->entry('assistant', $answer);
        $this->messages = array_slice($this->messages, -30);
        $this->remember();
        $this->open = true;
    }

    private function welcome(): string
    {
        $locale = Auth::user()?->locale ?: app()->getLocale();

        return $locale === 'ar'
            ? 'حياك الله طال عمرك! أنا معك هنا في ميزان. سم، وش تحب نسوي اليوم؟'
            : 'Hi. I am here in this workspace. Tell me what you want to do, and if I need a detail I will ask before I walk you through it.';
    }

    /**
     * @return array{role: string, content: string, at: string}
     */
    private function entry(string $role, string $content): array
    {
        return [
            'role' => $role,
            'content' => $content,
            'at' => $this->stamp(),
        ];
    }

    private function stamp(): string
    {
        return now()->toIso8601String();
    }

    private function moment(?string $at): Carbon
    {
        return $at ? Carbon::parse($at) : now();
    }

    /**
     * Rows for the thread: a date chip whenever the day changes, then the message.
     *
     * @return list<array{type: string, role?: string, content?: string, time?: string, iso?: string, label?: string}>
     */
    #[Computed]
    public function transcript(): array
    {
        $rows = [];
        $previousDay = null;

        foreach ($this->messages as $message) {
            $at = isset($message['at']) ? (string) $message['at'] : null;
            $day = $this->moment($at)->toDateString();

            if ($day !== $previousDay) {
                $rows[] = ['type' => 'day', 'label' => $this->dayLabel($at)];
                $previousDay = $day;
            }

            $content = (string) ($message['content'] ?? '');
            $role = (string) ($message['role'] ?? 'assistant');

            $rows[] = [
                'type' => 'message',
                'role' => $role,
                'content' => $content,
                'html' => $role !== 'user' ? $this->formatMessage($content) : null,
                'dir' => $this->messageDir($content),
                'time' => $this->timeLabel($at),
                'iso' => $at ?? '',
            ];
        }

        return $rows;
    }

    private function formatMessage(string $content): string
    {
        return Str::markdown($content, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    private function messageDir(string $content): string
    {
        return preg_match('/\p{Arabic}/u', $content) === 1 ? 'rtl' : 'ltr';
    }

    private function dayLabel(?string $at): string
    {
        $moment = $this->moment($at);
        $arabic = app()->getLocale() === 'ar';

        if ($moment->isToday()) {
            return $arabic ? 'اليوم' : 'Today';
        }

        if ($moment->isYesterday()) {
            return $arabic ? 'أمس' : 'Yesterday';
        }

        return $moment->locale(app()->getLocale())->isoFormat($arabic ? 'D MMMM YYYY' : 'D MMM YYYY');
    }

    private function timeLabel(?string $at): string
    {
        return $this->moment($at)->locale(app()->getLocale())->isoFormat('h:mm A');
    }

    private function sessionKey(): string
    {
        return 'platform-assistant.'.$this->assistantUser.'.'.$this->generation;
    }

    private function workspace(): ?Company
    {
        return $this->workspaceId ? Auth::user()->companies()->whereKey($this->workspaceId)->first() : null;
    }

    private function workspaceAccess(): string
    {
        $company = $this->workspace();
        if (! $company) {
            return 'none';
        }
        $membership = Auth::user()->companyMembership($company);

        return hash('sha256', json_encode([
            $company->id, $membership?->role, $membership?->sections, $membership?->allowed_sections,
            SiteSettings::disabledSections(), Auth::user()->site_admin,
        ]));
    }

    private function threadKey(): string
    {
        return $this->sessionKey().'.'.$this->accessKey;
    }

    private function remember(): void
    {
        session([$this->threadKey().'.messages' => $this->messages]);
    }
};
?>

<div
    @class(['platform-assistant', 'platform-assistant--rtl' => \App\Support\Locales::isRtl()])
    data-test="platform-assistant"
    data-side="{{ \App\Support\Locales::isRtl() ? 'left' : 'right' }}"
>
    @if ($open)
        <section
            class="platform-assistant__panel"
            role="dialog"
            aria-modal="false"
            aria-labelledby="platform-assistant-title"
            data-test="platform-assistant-panel"
        >
            <header class="platform-assistant__header">
                <div class="platform-assistant__brand">
                    <img src="{{ asset(config('brand.logo_dark')) }}" alt="mezan" class="platform-assistant__wordmark">
                    <p id="platform-assistant-title" class="platform-assistant__title">{{ __('mezan assistant') }}</p>
                    <p class="platform-assistant__subtitle">{{ $guiding ? trans('assistant.title') : __('Answers stay inside your signed-in workspace.') }}</p>
                </div>
                <div class="platform-assistant__header-actions">
                    @if ($setup)
                        <button type="button" class="platform-assistant__clear" wire:click="switchGuide">
                            {{ $guiding ? trans('assistant.pause') : trans('assistant.resume') }}
                        </button>
                    @endif
                    @if (! $guiding)
                        <button type="button" class="platform-assistant__clear" wire:click="clear" data-test="platform-assistant-clear">
                            {{ __('Clear chat') }}
                        </button>
                    @endif
                    <button type="button" class="platform-assistant__icon-btn" wire:click="close" aria-label="{{ __('Close') }}">
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                        </svg>
                    </button>
                </div>
            </header>

            @if ($guiding)
                @include('partials.assistant-setup', ['guide' => $this->guide])
            @else
            <div
                class="platform-assistant__thread"
                dir="{{ \App\Support\Locales::dir() }}"
                data-test="platform-assistant-thread"
                x-data
                x-init="
                    const pin = () => { $el.scrollTop = $el.scrollHeight }
                    pin()
                    new MutationObserver(() => pin()).observe($el, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style'] })
                "
            >
                @foreach ($this->transcript as $row)
                    @if ($row['type'] === 'day')
                        <div class="platform-assistant__day">
                            <span>{{ $row['label'] }}</span>
                        </div>
                    @else
                        <div @class([
                            'platform-assistant__row',
                            'platform-assistant__row--out' => $row['role'] === 'user',
                            'platform-assistant__row--in' => $row['role'] !== 'user',
                        ])>
                            <div class="platform-assistant__bubble" dir="{{ $row['dir'] }}">
                                @if (! empty($row['html']))
                                    <div class="platform-assistant__text platform-assistant__text--rich" dir="{{ $row['dir'] }}">{!! $row['html'] !!}</div>
                                @else
                                    <div class="platform-assistant__text" dir="{{ $row['dir'] }}">{{ $row['content'] }}</div>
                                @endif
                                <time class="platform-assistant__time" datetime="{{ $row['iso'] }}">{{ $row['time'] }}</time>
                            </div>
                        </div>
                    @endif
                @endforeach
                @if ($registeredSlug)
                    <nav class="platform-assistant__next">
                        <a href="{{ route('companies.edit', ['company' => $registeredSlug]) }}">{{ trans('assistant.profile') }}</a>
                        <a href="{{ route('opening-balances.index', ['company' => $registeredSlug]) }}">{{ __('Opening balances') }}</a>
                    </nav>
                @endif
                <div class="platform-assistant__row platform-assistant__row--in" wire:loading.flex wire:target="reply" data-test="assistant-typing">
                    <div class="platform-assistant__bubble platform-assistant__typing" dir="ltr" aria-label="{{ __('Typing') }}">
                        <span class="platform-assistant__dots"><i></i><i></i><i></i></span>
                    </div>
                </div>
            </div>

            <form
                class="platform-assistant__composer"
                dir="{{ \App\Support\Locales::dir() }}"
                x-data="{ busy: false }"
                x-on:submit.prevent="
                    if (busy) return
                    const text = $refs.draft.value.trim()
                    if (text === '') return
                    busy = true
                    $refs.draft.value = ''
                    try {
                        await $wire.send(text)
                        await $wire.reply()
                    } finally {
                        busy = false
                    }
                "
            >
                <label class="sr-only" for="platform-assistant-draft">{{ __('Message') }}</label>
                <textarea
                    id="platform-assistant-draft"
                    x-ref="draft"
                    wire:model="draft"
                    rows="1"
                    maxlength="1000"
                    dir="auto"
                    placeholder="{{ __('Ask about a screen or a task') }}"
                    data-test="platform-assistant-input"
                    x-on:keydown.enter.prevent="if (! $event.shiftKey) $el.form.requestSubmit()"
                ></textarea>
                <button type="submit" class="platform-assistant__send" x-bind:disabled="busy" wire:loading.attr="disabled" wire:target="reply" data-test="platform-assistant-send" aria-label="{{ __('Send') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M3.4 11.2 20.2 4.3c.8-.3 1.6.5 1.3 1.3l-6.9 16.8c-.3.8-1.4.9-1.9.2l-3.6-5.1-5.1-3.6c-.7-.5-.6-1.6.2-1.9Z" fill="currentColor"/>
                    </svg>
                </button>
            </form>
            @endif
        </section>
    @endif

    <button
        type="button"
        class="platform-assistant__launcher"
        wire:click="toggle"
        aria-expanded="{{ $open ? 'true' : 'false' }}"
        data-test="platform-assistant-toggle"
    >
        <span class="platform-assistant__launcher-mark" aria-hidden="true">
            <img src="{{ asset(config('brand.logo_mark')) }}" alt="">
        </span>
        <span>{{ $open ? __('Hide') : trans('assistant.label') }}</span>
        @if (! $open && $setup)
            <span dir="ltr">{{ $this->guide->score() }}%</span>
        @endif
    </button>

    <style>
        .platform-assistant {
            position: fixed;
            z-index: 60;
            right: 1.25rem;
            left: auto;
            bottom: 1.25rem;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 0.75rem;
            width: max-content;
            max-width: calc(100vw - 2.5rem);
            font-family: inherit;
        }

        .platform-assistant--rtl {
            right: auto;
            left: 1.25rem;
            align-items: flex-start;
        }

        .platform-assistant__launcher {
            display: inline-flex;
            align-items: center;
            gap: 0.55rem;
            height: 3rem;
            padding: 0 0.95rem 0 0.7rem;
            border: 1px solid color-mix(in srgb, var(--foreground, #0a0e24) 12%, transparent);
            border-radius: 999px;
            background: var(--mezan-midnight, #151b3d);
            color: #f7f4ee;
            box-shadow: 0 10px 28px -16px color-mix(in srgb, var(--mezan-ink, #0a0e24) 70%, transparent);
            cursor: pointer;
        }

        .platform-assistant__launcher-mark {
            display: grid;
            place-items: center;
            width: 1.85rem;
            height: 1.85rem;
            border-radius: 999px;
            background: #f7f4ee;
        }

        .platform-assistant__launcher-mark img {
            width: 0.85rem;
            height: auto;
        }

        .platform-assistant__brand {
            display: grid;
            gap: 0.15rem;
        }

        .platform-assistant__wordmark {
            height: 1.15rem;
            width: auto;
        }

        .platform-assistant__icon-btn svg {
            width: 1.05rem;
            height: 1.05rem;
        }

        .platform-assistant__panel {
            width: min(30rem, calc(100vw - 2.5rem));
            height: min(44rem, calc(100vh - 6.25rem));
            height: min(44rem, calc(100dvh - 6.25rem));
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border-radius: 1.15rem;
            background: #efeae2;
            color: #111b21;
            box-shadow: 0 18px 48px -24px rgba(11, 20, 26, 0.55);
        }

        .platform-assistant__header-actions {
            display: flex;
            align-items: center;
            gap: 0.2rem;
            flex: none;
        }

        .platform-assistant__clear {
            border: 1px solid rgba(247, 244, 238, 0.28);
            background: transparent;
            color: inherit;
            border-radius: 999px;
            padding: 0.28rem 0.65rem;
            font: inherit;
            font-size: 0.72rem;
            line-height: 1.2;
            white-space: nowrap;
            cursor: pointer;
        }

        .platform-assistant__clear:hover {
            background: rgba(247, 244, 238, 0.1);
        }

        .platform-assistant__header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.95rem 1rem;
            border-bottom: 1px solid color-mix(in srgb, var(--foreground, #0a0e24) 8%, transparent);
            background: color-mix(in srgb, var(--mezan-midnight, #151b3d) 96%, white);
            color: #f7f4ee;
        }

        .platform-assistant__title {
            margin: 0;
            font-size: 0.95rem;
            font-weight: 650;
            letter-spacing: -0.01em;
        }

        .platform-assistant__subtitle {
            margin: 0.15rem 0 0;
            font-size: 0.75rem;
            opacity: 0.72;
        }

        .platform-assistant__icon-btn {
            display: grid;
            place-items: center;
            width: 2rem;
            height: 2rem;
            border: 0;
            border-radius: 999px;
            background: transparent;
            color: inherit;
            cursor: pointer;
        }

        .platform-assistant__icon-btn:hover,
        .platform-assistant__launcher:hover {
            filter: brightness(1.06);
        }

        .platform-assistant__thread {
            flex: 1 1 auto;
            min-height: 0;
            overflow-x: hidden;
            overflow-y: auto;
            scrollbar-gutter: stable;
            scrollbar-width: thin;
            scrollbar-color: rgba(17, 27, 33, 0.35) transparent;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            align-items: stretch;
            gap: 0.2rem;
            padding: 0.7rem 0.75rem 0.45rem;
            background-color: #efeae2;
            background-image: radial-gradient(rgba(17, 27, 33, 0.035) 0.6px, transparent 0.6px);
            background-size: 12px 12px;
        }

        .platform-assistant__thread::-webkit-scrollbar {
            width: 8px;
        }

        .platform-assistant__thread::-webkit-scrollbar-thumb {
            background: rgba(17, 27, 33, 0.35);
            border-radius: 999px;
        }

        .platform-assistant__day {
            align-self: center;
            margin: 0.35rem 0 0.15rem;
        }

        .platform-assistant__day span {
            display: inline-block;
            padding: 0.28rem 0.7rem;
            border-radius: 0.45rem;
            background: #fff;
            color: #54656f;
            font-size: 0.75rem;
            line-height: 1;
            box-shadow: 0 1px 0.5px rgba(11, 20, 26, 0.13);
        }

        .platform-assistant__row {
            display: block;
            flex: none;
            width: 100%;
            height: auto;
            margin: 0.12rem 0;
        }

        .platform-assistant__row--in {
            text-align: start;
        }

        .platform-assistant__row--out {
            text-align: end;
        }

        .platform-assistant__next {
            display: flex;
            flex-wrap: wrap;
            gap: .5rem;
            margin-block: .5rem;
        }

        .platform-assistant__next a {
            color: #076954;
            background: #fff;
            border-radius: .75rem;
            padding: .5rem .75rem;
            font-size: .86rem;
            font-weight: 600;
            text-decoration: underline;
        }

        .platform-assistant__bubble {
            position: relative;
            display: inline-block;
            vertical-align: top;
            width: auto;
            max-width: 86%;
            height: auto;
            margin: 0.1rem 0;
            padding: 0.65rem 0.85rem 0.45rem;
            border-radius: 0.85rem;
            color: #111b21;
            font-size: 0.88rem;
            line-height: 1.65;
            text-align: left;
            white-space: normal;
            overflow-wrap: break-word;
            box-shadow: 0 1px 2px rgba(11, 20, 26, 0.08);
        }

        .platform-assistant__row--in .platform-assistant__bubble {
            background: #fff;
            border: 1px solid rgba(17, 27, 33, 0.06);
        }

        .platform-assistant__row--out .platform-assistant__bubble {
            background: #d9fdd3;
            max-width: 78%;
        }

        .platform-assistant__bubble::after {
            content: "";
            position: absolute;
            top: 0;
            width: 8px;
            height: 13px;
        }

        .platform-assistant__thread[dir="ltr"] .platform-assistant__row--in .platform-assistant__bubble::after {
            left: -6px;
            background: #fff;
            clip-path: polygon(100% 0, 0 0, 100% 100%);
        }

        .platform-assistant__thread[dir="ltr"] .platform-assistant__row--out .platform-assistant__bubble::after {
            right: -6px;
            background: #d9fdd3;
            clip-path: polygon(0 0, 100% 0, 0 100%);
        }

        .platform-assistant__thread[dir="rtl"] .platform-assistant__row--in .platform-assistant__bubble::after {
            right: -6px;
            background: #fff;
            clip-path: polygon(0 0, 100% 0, 0 100%);
        }

        .platform-assistant__thread[dir="rtl"] .platform-assistant__row--out .platform-assistant__bubble::after {
            left: -6px;
            background: #d9fdd3;
            clip-path: polygon(100% 0, 0 0, 100% 100%);
        }

        .platform-assistant__bubble[dir="ltr"] .platform-assistant__text {
            direction: ltr !important;
            text-align: left !important;
            unicode-bidi: isolate;
        }

        .platform-assistant__bubble[dir="rtl"] .platform-assistant__text {
            direction: rtl !important;
            text-align: right !important;
            unicode-bidi: isolate;
        }

        .platform-assistant__text {
            display: block;
            margin: 0;
            padding: 0;
            white-space: pre-wrap;
            overflow-wrap: break-word;
        }

        .platform-assistant__text--rich {
            white-space: normal;
        }

        .platform-assistant__text--rich > :first-child {
            margin-top: 0;
        }

        .platform-assistant__text--rich > :last-child {
            margin-bottom: 0;
        }

        .platform-assistant__text--rich p {
            margin: 0 0 0.55rem;
        }

        .platform-assistant__text--rich strong {
            font-weight: 700;
            color: #0b141a;
        }

        .platform-assistant__text--rich ul,
        .platform-assistant__text--rich ol {
            margin: 0.45rem 0 0.65rem;
            padding-inline-start: 1.25rem;
        }

        .platform-assistant__text--rich ul {
            list-style-type: disc;
        }

        .platform-assistant__text--rich ol {
            list-style-type: decimal;
        }

        .platform-assistant__text--rich li {
            margin: 0.25rem 0;
            padding-inline-start: 0.15rem;
        }

        .platform-assistant__text--rich li::marker {
            color: #0f766e;
            font-weight: 600;
        }

        .platform-assistant__text--rich code {
            padding: 0.1rem 0.35rem;
            border-radius: 0.3rem;
            background: rgba(15, 118, 110, 0.08);
            color: #0f766e;
            font-size: 0.82em;
            direction: ltr;
            unicode-bidi: isolate;
        }

        .platform-assistant__text--rich h1,
        .platform-assistant__text--rich h2,
        .platform-assistant__text--rich h3,
        .platform-assistant__text--rich h4 {
            margin: 0.6rem 0 0.35rem;
            font-size: 0.92rem;
            font-weight: 700;
            color: #0b141a;
        }

        .platform-assistant__time {
            display: block;
            margin-top: 0.35rem;
            color: #667781;
            font-size: 0.68rem;
            line-height: 1;
            text-align: end;
            white-space: nowrap;
        }

        .platform-assistant__typing {
            min-width: 3.4rem;
            padding: 0.55rem 0.75rem;
        }

        .platform-assistant__dots {
            display: inline-flex;
            align-items: center;
            gap: 0.22rem;
            height: 0.7rem;
        }

        .platform-assistant__dots i {
            width: 0.38rem;
            height: 0.38rem;
            border-radius: 999px;
            background: #667781;
            animation: platform-assistant-dot 1.1s infinite ease-in-out;
        }

        .platform-assistant__dots i:nth-child(2) {
            animation-delay: 0.15s;
        }

        .platform-assistant__dots i:nth-child(3) {
            animation-delay: 0.3s;
        }

        @keyframes platform-assistant-dot {
            0%, 80%, 100% { opacity: 0.25; transform: translateY(0); }
            40% { opacity: 1; transform: translateY(-2px); }
        }

        .platform-assistant__composer {
            display: flex;
            align-items: flex-end;
            gap: 0.45rem;
            padding: 0.55rem 0.6rem 0.65rem;
            background: #f0f2f5;
        }

        .platform-assistant__composer textarea {
            flex: 1;
            min-height: 2.6rem;
            max-height: 6.5rem;
            resize: none;
            border: 0;
            border-radius: 1.3rem;
            background: #fff;
            color: #111b21;
            padding: 0.7rem 0.9rem;
            font: inherit;
            font-size: 0.92rem;
            line-height: 1.35;
            text-align: start;
        }

        .platform-assistant__composer textarea:focus {
            outline: none;
        }

        .platform-assistant__send {
            display: grid;
            place-items: center;
            flex: none;
            width: 2.6rem;
            height: 2.6rem;
            border: 0;
            border-radius: 999px;
            background: #00a884;
            color: #fff;
            cursor: pointer;
        }

        .platform-assistant__send svg {
            width: 1.15rem;
            height: 1.15rem;
        }

        .platform-assistant__composer[dir="rtl"] .platform-assistant__send svg {
            transform: scaleX(-1);
        }

        .platform-assistant__send:disabled {
            opacity: 0.6;
            cursor: progress;
        }

        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
        }

        @media (max-width: 640px) {
            .platform-assistant {
                right: 0.75rem;
                left: auto;
                bottom: 0.75rem;
            }

            .platform-assistant--rtl {
                right: auto;
                left: 0.75rem;
            }
        }
    </style>
</div>
