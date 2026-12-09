<?php

use App\Support\Assistant\PlatformAssistant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

new class extends Component
{
    public bool $open = false;

    public string $draft = '';

    /** @var list<array{role: string, content: string}> */
    public array $messages = [];

    public function mount(): void
    {
        $stored = session($this->sessionKey(), []);
        $this->messages = is_array($stored) ? array_values($stored) : [];

        if ($this->messages === []) {
            $this->messages = [[
                'role' => 'assistant',
                'content' => $this->welcome(),
            ]];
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

    public function send(PlatformAssistant $assistant): void
    {
        $user = Auth::user();

        if ($user === null) {
            return;
        }

        $message = trim($this->draft);

        if ($message === '') {
            return;
        }

        $this->validate([
            'draft' => ['required', 'string', 'max:1000'],
        ]);

        $key = 'platform-assistant:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 20)) {
            $this->messages[] = [
                'role' => 'assistant',
                'content' => app()->getLocale() === 'ar'
                    ? 'وصلت للحد اللحظي. جرّب مرة ثانية بعد دقيقة.'
                    : 'You have reached the short limit. Try again in a minute.',
            ];
            $this->remember();

            return;
        }

        RateLimiter::hit($key, 60);

        $history = $this->messages;
        $this->messages[] = ['role' => 'user', 'content' => $message];
        $this->draft = '';

        $company = app()->bound('current_company')
            ? app('current_company')
            : $user->currentCompany;

        $this->messages[] = [
            'role' => 'assistant',
            'content' => $assistant->reply(
                $message,
                $history,
                (string) ($user->locale ?: app()->getLocale()),
                $company?->name,
            ),
        ];

        $this->messages = array_slice($this->messages, -30);
        $this->remember();
        $this->open = true;
    }

    private function welcome(): string
    {
        $locale = Auth::user()?->locale ?: app()->getLocale();

        return $locale === 'ar'
            ? 'مرحبًا. اسألني عن الفواتير، التقارير، البنوك، أو الموارد البشرية وأوجّهك للشاشة المناسبة.'
            : 'Hello. Ask me about invoices, reports, banking, or human resources and I will point you to the right screen.';
    }

    private function sessionKey(): string
    {
        return 'platform-assistant.messages.'.(Auth::id() ?? 'guest');
    }

    private function remember(): void
    {
        session([$this->sessionKey() => $this->messages]);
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
                    <p class="platform-assistant__subtitle">{{ __('Answers stay inside your signed-in workspace.') }}</p>
                </div>
                <button type="button" class="platform-assistant__icon-btn" wire:click="close" aria-label="{{ __('Close') }}">
                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                        <path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                    </svg>
                </button>
            </header>

            <div class="platform-assistant__thread" data-test="platform-assistant-thread">
                @foreach ($messages as $message)
                    <div @class([
                        'platform-assistant__bubble',
                        'platform-assistant__bubble--user' => $message['role'] === 'user',
                        'platform-assistant__bubble--assistant' => $message['role'] !== 'user',
                    ])>
                        {{ $message['content'] }}
                    </div>
                @endforeach
            </div>

            <form class="platform-assistant__composer" wire:submit="send">
                <label class="sr-only" for="platform-assistant-draft">{{ __('Message') }}</label>
                <textarea
                    id="platform-assistant-draft"
                    wire:model="draft"
                    rows="2"
                    maxlength="1000"
                    placeholder="{{ __('Ask about a screen or a task') }}"
                    data-test="platform-assistant-input"
                ></textarea>
                <button type="submit" class="platform-assistant__send" wire:loading.attr="disabled" wire:target="send" data-test="platform-assistant-send">
                    <span wire:loading.remove wire:target="send">{{ __('Send') }}</span>
                    <span wire:loading wire:target="send">{{ __('Sending') }}</span>
                </button>
            </form>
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
        <span>{{ $open ? __('Hide') : __('Assistant') }}</span>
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
            width: min(24.5rem, calc(100vw - 2.5rem));
            height: min(34rem, calc(100vh - 7.5rem));
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border: 1px solid color-mix(in srgb, var(--foreground, #0a0e24) 10%, transparent);
            border-radius: 1.15rem;
            background: var(--background, #f7f4ee);
            color: var(--foreground, #0a0e24);
            box-shadow: 0 24px 48px -28px color-mix(in srgb, var(--mezan-ink, #0a0e24) 55%, transparent);
        }

        .platform-assistant__header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 1rem;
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
            flex: 1;
            overflow: auto;
            display: flex;
            flex-direction: column;
            gap: 0.65rem;
            padding: 1rem;
        }

        .platform-assistant__bubble {
            max-width: 88%;
            padding: 0.7rem 0.8rem;
            border-radius: 0.9rem;
            font-size: 0.875rem;
            line-height: 1.55;
            white-space: pre-wrap;
        }

        .platform-assistant__bubble--assistant {
            align-self: flex-start;
            background: color-mix(in srgb, var(--mezan-mint, #3ddc97) 16%, var(--background, #fff));
            border: 1px solid color-mix(in srgb, var(--mezan-emerald, #12b886) 22%, transparent);
        }

        .platform-assistant__bubble--user {
            align-self: flex-end;
            background: var(--mezan-midnight, #151b3d);
            color: #f7f4ee;
        }

        .platform-assistant__composer {
            display: grid;
            grid-template-columns: 1fr auto;
            gap: 0.5rem;
            align-items: end;
            padding: 0.75rem;
            border-top: 1px solid color-mix(in srgb, var(--foreground, #0a0e24) 8%, transparent);
        }

        .platform-assistant__composer textarea {
            width: 100%;
            resize: none;
            border: 1px solid color-mix(in srgb, var(--foreground, #0a0e24) 14%, transparent);
            border-radius: 0.8rem;
            background: transparent;
            color: inherit;
            padding: 0.65rem 0.75rem;
            font: inherit;
            font-size: 0.875rem;
            line-height: 1.4;
        }

        .platform-assistant__composer textarea:focus {
            outline: 2px solid color-mix(in srgb, var(--mezan-emerald, #12b886) 55%, transparent);
            outline-offset: 1px;
        }

        .platform-assistant__send {
            height: 2.5rem;
            padding: 0 0.9rem;
            border: 0;
            border-radius: 0.8rem;
            background: var(--mezan-emerald, #12b886);
            color: #06281c;
            font: inherit;
            font-size: 0.8125rem;
            font-weight: 650;
            cursor: pointer;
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
