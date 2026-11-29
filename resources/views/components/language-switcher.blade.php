@props([
    'except' => [],
    'variant' => 'links',
])

@php
    $except = array_map('strval', (array) $except);
    $locales = collect(\App\Support\Locales::options())
        ->reject(fn ($label, $code) => in_array((string) $code, $except, true))
        ->all();
    $current = app()->getLocale();
    $currentLabel = \App\Support\Locales::label($current);
@endphp

@if ($variant === 'globe')
    <details {{ $attributes->class('mizan-lang-switch relative') }} data-test="language-switcher">
        <summary
            class="mizan-lang-switch__button inline-flex size-10 cursor-pointer list-none items-center justify-center rounded-lg border border-border bg-card text-foreground shadow-sm transition hover:border-primary/40 hover:text-primary [&::-webkit-details-marker]:hidden"
            aria-label="{{ __('Language') }}: {{ $currentLabel }}"
        >
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-5" aria-hidden="true">
                <circle cx="12" cy="12" r="10" />
                <path d="M2 12h20" />
                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z" />
            </svg>
        </summary>

        <div class="absolute end-0 z-50 mt-2 min-w-40 overflow-hidden rounded-xl border border-border bg-card py-1 shadow-lg">
            @foreach ($locales as $code => $label)
                @if ($code === $current)
                    <span class="flex items-center justify-between gap-3 px-3 py-2.5 text-sm font-semibold text-primary" aria-current="true">
                        {{ $label }}
                        <span class="size-1.5 rounded-full bg-primary" aria-hidden="true"></span>
                    </span>
                @else
                    <a
                        href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}"
                        class="block px-3 py-2.5 text-sm text-muted-foreground transition hover:bg-muted hover:text-primary"
                        hreflang="{{ str_replace('_', '-', $code) }}"
                    >{{ $label }}</a>
                @endif
            @endforeach
        </div>
    </details>
@else
    <nav aria-label="{{ __('Language') }}" {{ $attributes->class('flex items-center justify-center gap-2 text-sm') }} data-test="language-switcher">
        @foreach ($locales as $code => $label)
            @if ($code === $current)
                <span class="font-medium text-foreground" aria-current="true">{{ $label }}</span>
            @else
                <a
                    href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}"
                    class="text-muted-foreground hover:text-foreground"
                    hreflang="{{ str_replace('_', '-', $code) }}"
                >{{ $label }}</a>
            @endif
            @if (! $loop->last)
                <span class="text-muted-foreground/50" aria-hidden="true">·</span>
            @endif
        @endforeach
    </nav>
@endif
