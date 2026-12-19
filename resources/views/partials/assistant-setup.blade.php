@php
    $step = $setup['step'];
    $values = $setup['values'];
    $fields = $guide->fields();
    $defaults = $guide->defaults();
    $options = $guide->choices($step);
    $score = $guide->score();
    $review = $step === 'review';
    $documents = $step === 'documents';
    $required = $guide->missingRequired();
    $next = $guide->nextQuestion();
    $canRead = filled(config('services.openai.key'));
@endphp
<div class="setup-chat" dir="{{ \App\Support\Locales::dir() }}" data-test="assistant-setup"
     x-data="{ uploading: false, failed: false, attaching: false }"
     x-on:livewire-upload-start="uploading = true; failed = false"
     x-on:livewire-upload-finish="uploading = false"
     x-on:livewire-upload-cancel="uploading = false"
     x-on:livewire-upload-error="uploading = false; failed = true">
    <div class="setup-chat__progress">
        <div class="setup-chat__line" aria-live="polite">
            <strong>{{ trans('assistant.progress') }}
                @if (isset($values['name']))
                    · <bdi>{{ \Illuminate\Support\Str::limit($values['name'], 34) }}</bdi>
                @endif
            </strong>
            <span dir="ltr" data-test="setup-score">{{ $score }}%</span>
        </div>
        <div role="progressbar" aria-label="{{ trans('assistant.progress') }}" aria-valuenow="{{ $score }}" aria-valuemin="0" aria-valuemax="100">
            <div style="width: {{ $score }}%"></div>
        </div>
        <div class="setup-chat__line">
            <small>{{ trans('assistant.count', ['done' => count($values), 'total' => count($fields)]) }}</small>
            @if (! $review)
                <button type="button" wire:click="reviewSetup" wire:loading.attr="disabled" x-bind:disabled="uploading">{{ trans('assistant.review') }}</button>
            @endif
        </div>
    </div>

    <fieldset class="setup-chat__body" x-bind:disabled="uploading" wire:loading.attr="disabled">
        <div class="setup-chat__scroll" wire:key="setup-thread-{{ $setup['revision'] }}" role="log" aria-live="polite"
             x-init="$nextTick(() => { const el = $el.querySelector('[data-latest]'); if (el) $el.scrollTop = Math.min(el.offsetTop - $el.offsetTop - 92, $el.scrollHeight) })">
            @if ($documents || ! $setupTurns)
                <div class="setup-chat__note">
                    @if ($documents)
                        <strong>{{ trans('assistant.hello', ['name' => auth()->user()->name]) }}</strong>
                    @endif
                    <p>{{ $guide->prompt() }}</p>
                    @unless ($setup['first'])
                        <p>{{ trans('assistant.existing') }}</p>
                    @endunless
                </div>
            @endif
            @foreach ($setupTurns as $turn)
                <div @class(['setup-chat__turn', 'setup-chat__note' => $turn['role'] === 'assistant', 'setup-chat__answer' => $turn['role'] === 'user'])
                    @if ($loop->last) data-latest @endif><bdi dir="auto">{{ $turn['content'] }}</bdi></div>
            @endforeach
            @if ($review)
                <div class="setup-chat__note">
                    <p>{{ trans('assistant.check') }}</p>
                    @if ($setup['extracted'])
                        <p>{{ trans('assistant.found', ['count' => count($setup['extracted'])]) }}</p>
                    @endif
                    @unless ($setup['first'])
                        <p>{{ trans('assistant.existing') }}</p>
                    @endunless
                </div>
            @elseif (! $documents)
                @if (isset($defaults[$step]))
                    <button type="button" class="setup-chat__suggest" wire:click="send('{{ $defaults[$step] }}')">
                        {{ trans('assistant.use', ['value' => $guide->display($step, (string) $defaults[$step])]) }}
                    </button>
                @endif
                @if ($options)
                    <select aria-label="{{ $fields[$step] }}" wire:change="send($event.target.value)">
                        <option value="" selected disabled>{{ trans('assistant.choose') }}</option>
                        @foreach ($options as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                @endif
            @endif

            @if (! $canRead && $documents)
                <small>{{ trans('assistant.offline') }}</small>
            @endif

            @if ($review)
                <div class="setup-chat__list">
                    @foreach ($fields as $key => $label)
                        <button type="button" wire:click="editSetup('{{ $key }}')" class="setup-chat__line" data-test="setup-edit-{{ $key }}">
                            <span>{{ $label }}
                                @if (isset($setup['extracted'][$key]))
                                    <small>{{ trans('assistant.from_file') }}</small>
                                @endif
                            </span>
                            <bdi>
                                @if (isset($values[$key]))
                                    {{ $guide->display($key, $values[$key]) }}
                                @elseif (in_array($key, $required, true))
                                    <span class="setup-chat__error">{{ trans('assistant.needed') }}</span>
                                @elseif (isset($defaults[$key]))
                                    <small>{{ trans('assistant.default') }}</small>{{ $guide->display($key, (string) $defaults[$key]) }}
                                @else
                                    <small>{{ trans('assistant.later') }}</small>
                                @endif
                            </bdi>
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m15 5 4 4M4 20l4-1L21 6l-4-4L4 15z"/></svg>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
        <div class="setup-chat__actions">
            <div wire:loading.flex wire:target="send" role="status" style="justify-content:space-between;gap:.5rem;align-items:center">
                <span dir="auto" class="setup-chat__pending" x-text="$wire.draft"></span>
                <span class="platform-assistant__dots" aria-label="{{ __('Typing') }}"><i></i><i></i><i></i></span>
            </div>
            @if ($canRead)
                <div class="setup-chat__upload" wire:key="attach-{{ $setup['revision'] }}"
                    x-init="attaching = @js($documents || $showAttachment)" x-show="attaching" x-cloak>
                    <small>{{ trans('assistant.privacy') }}</small>
                    <label class="setup-chat__suggest">
                        {{ trans('assistant.attach') }} <bdi>PDF · JPG · PNG · 5 MB</bdi>
                        <input type="file" wire:model="certificate" class="sr-only" accept=".pdf,.png,.jpg,.jpeg" data-test="setup-certificate">
                    </label>
                </div>
            @endif
            <p x-show="uploading" x-cloak role="status">{{ trans('assistant.reading') }}</p>
            <p x-show="failed" x-cloak class="setup-chat__error" role="alert">{{ trans('assistant.invalid_file') }}</p>
            @foreach (['draft', 'certificate'] as $property)
                @error($property)<p class="setup-chat__error" role="alert">{{ $message }}</p>@enderror
            @endforeach
            @if ($manualValue !== null)
                <button type="button" class="setup-chat__suggest" wire:click="useManualValue">
                    {{ trans('assistant.use', ['value' => \Illuminate\Support\Str::limit($manualValue, 55)]) }}
                </button>
            @endif
            @if ($review)
                @if ($required)
                    <small>{{ trans('assistant.required') }}</small>
                    <button type="button" class="setup-chat__primary" wire:click="editSetup('{{ reset($required) }}')">{{ trans('assistant.complete_required') }}</button>
                @else
                    <small>{{ trans('assistant.final_note') }}</small>
                    <button type="button" class="setup-chat__primary" wire:click="confirmSetup" data-test="setup-confirm">
                        <span wire:loading.remove wire:target="confirmSetup">{{ trans('assistant.create') }}</span>
                        <span wire:loading wire:target="confirmSetup">{{ trans('assistant.creating') }}</span>
                    </button>
                @endif
                @if ($next)
                    <button type="button" wire:click="continueSetup">{{ trans('assistant.follow_up') }}</button>
                @endif
            @else
                <div class="setup-chat__line">
                    <button type="button" wire:click="send('skip')" data-test="setup-skip">
                        {{ $documents ? trans('assistant.manual') : trans('assistant.skip') }}
                    </button>
                    <small>{{ $fields[$step] ?? trans('assistant.saved') }}</small>
                </div>
            @endif
            <form wire:submit="send" class="setup-chat__line">
                @if ($canRead)
                    <button type="button" class="setup-chat__clip" x-on:click="attaching = !attaching"
                        x-bind:aria-expanded="attaching" aria-label="{{ trans('assistant.attach') }}" title="{{ trans('assistant.attach') }}">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                            <path d="m21 11-9 9a6 6 0 0 1-8.5-8.5l9-9a4 4 0 0 1 5.7 5.7l-9 9a2 2 0 0 1-2.8-2.8l8-8"/>
                        </svg>
                    </button>
                @endif
                <textarea dir="auto" wire:model="draft" maxlength="1000" rows="1" autocomplete="off"
                    x-on:keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); $el.form.requestSubmit() }"
                    aria-label="{{ __('Message') }}" data-test="setup-answer" placeholder="{{ trans('assistant.answer') }}"></textarea>
                <button type="submit" class="setup-chat__primary">{{ __('Send') }}</button>
            </form>
        </div>
    </fieldset>
</div>

<style>
    .setup-chat {
        --accent: #076954;
        background: #f4f6f8; color: #18223a; font-size: .89rem; line-height: 1.55;
        text-align: start; overflow-wrap: anywhere;
    }
    .setup-chat, .setup-chat__body { display: flex; flex: 1; min-height: 0; min-width: 0; flex-direction: column; }
    .setup-chat__progress, .setup-chat__actions { background: white; padding: .8rem 1rem; display: grid; gap: .5rem; }
    .setup-chat__line { display: flex; align-items: center; justify-content: space-between; gap: .6rem; }
    .setup-chat__progress span { font-weight: 750; color: var(--accent); font-variant-numeric: tabular-nums; }
    .setup-chat [role=progressbar] { height: .45rem; border-radius: 1rem; overflow: hidden; background: #e7eeed; }
    .setup-chat [role=progressbar] div { height: 100%; background: #0a987c; transition: width .3s; }
    .setup-chat small { display: block; color: #536276; font-size: .77rem; }
    .setup-chat button, .setup-chat label { cursor: pointer; color: var(--accent); font-weight: 600; }
    .setup-chat button:hover { text-decoration: underline; }
    .setup-chat label:focus-within, .setup-chat :focus-visible { outline: 2px solid #079578; outline-offset: 2px; }
    .setup-chat__scroll { overflow-y: auto; padding: 1rem; flex: 1; display: flex; flex-direction: column; gap: .7rem; scrollbar-width: thin; }
    .setup-chat__turn { white-space: pre-wrap; line-height: 1.7; max-width: 93%; align-self: start; }
    .setup-chat__pending { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    .setup-chat__clip { padding: .45rem; border-radius: 50%; background: #e0f6ef; }
    .setup-chat__scroll > * { flex: none; }
    .setup-chat__note, .setup-chat__upload, .setup-chat__list, .setup-chat__answer {
        border: 1px solid #e2e7ed; border-radius: 1rem; background: white; padding: .9rem 1rem;
        box-shadow: 0 2px 5px #15203a06;
    }
    .setup-chat__note { border-start-start-radius: .2rem; }
    .setup-chat__note strong { font-size: 1rem; }
    .setup-chat__note p { margin-top: .35rem; }
    .setup-chat__upload { display: grid; justify-items: center; padding: .5rem; border: 1px dashed #8fc4b8; text-align: center; }
    .setup-chat__upload svg, .setup-chat__list svg { color: var(--accent); flex: none; }
    .setup-chat .setup-chat__answer { background: #dcf5eb; align-self: end; max-width: 85%; text-align: start; padding: .5rem .85rem; border-end-end-radius: .15rem; }
    .setup-chat .setup-chat__suggest { background: #e0f6ef; border-radius: .7rem; display: inline-block; padding: .45rem .75rem; margin-top: .45rem; }
    .setup-chat__list { padding: 0; overflow: hidden; }
    .setup-chat__list button { width: 100%; text-align: start; padding: .75rem; font-size: .8rem; }
    .setup-chat__list button + button { border-top: 1px solid #eef1f5; }
    .setup-chat__list button > span { flex: 1; }
    .setup-chat__list bdi { color: #18223a; max-width: 52%; }
    .setup-chat__actions { border-top: 1px solid #e2e7ed; }
    .setup-chat textarea, .setup-chat select { background: #fff; color: #18223a; border: 1px solid #cdd6df; border-radius: .75rem; padding: .65rem .75rem; width: 100%; min-width: 0; font-size: 1rem; }
    .setup-chat textarea { field-sizing: content; max-height: 6rem; resize: none; }
    .setup-chat__actions { max-height: 62%; overflow-y: auto; }
    .setup-chat .setup-chat__primary { background: var(--accent); color: white; padding: .7rem 1rem; border-radius: .75rem; flex: none; }
    .setup-chat__error { color: #a32b25; }
    .setup-chat__body:disabled { opacity: .75; }
    @media (max-height: 590px) {
        .setup-chat__progress, .setup-chat__actions { padding: .35rem .65rem; gap: .2rem; }
        .setup-chat__body { overflow-y: auto; }
        .setup-chat__scroll { flex: 1 0 auto; }
    }
</style>
