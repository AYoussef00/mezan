@props(['title' => null])

@php
    $appName = (string) config('app.name', 'MEZAN');
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head', ['title' => $title])
    </head>
    <body class="mezan-auth-cloud antialiased">
        <div class="mezan-auth-cloud__shell">
            <aside class="mezan-auth-cloud__brand-panel" aria-hidden="false">
                <div class="mezan-auth-cloud__brand-pattern" aria-hidden="true"></div>
                <div class="mezan-auth-cloud__brand-copy">
                    <a href="{{ route('home') }}" class="mezan-auth-cloud__brand" wire:navigate>
                        <x-brand-wordmark light class="mezan-auth-cloud__logo" />
                    </a>
                    <p class="mezan-auth-cloud__eyebrow">{{ __('MEZAN Cloud Login') }}</p>
                    <h1 class="mezan-auth-cloud__headline">{{ __('Clarity in the numbers. Confidence in every decision.') }}</h1>
                    <p class="mezan-auth-cloud__lede">{{ __('Sign in to manage accounts, invoices, and reports from one place.') }}</p>
                    <ul class="mezan-auth-cloud__points">
                        <li>{{ __('Cloud accounting built for Saudi businesses') }}</li>
                        <li>{{ __('Invoices, reports, and day-to-day operations') }}</li>
                        <li>{{ __('Arabic-first experience, ready when you are') }}</li>
                    </ul>
                </div>
            </aside>

            <main class="mezan-auth-cloud__stage">
                <div class="mezan-auth-cloud__stage-pattern" aria-hidden="true"></div>

                <div class="mezan-auth-cloud__toolbar">
                    <a href="{{ route('home') }}" class="mezan-auth-cloud__home-link" wire:navigate>{{ __('Back to home') }}</a>
                    <x-language-switcher variant="globe" class="mezan-auth-cloud__langs" :except="['fr']" />
                </div>

                <div class="mezan-auth-cloud__panel">
                    <a href="{{ route('home') }}" class="mezan-auth-cloud__mobile-brand" wire:navigate>
                        <x-brand-wordmark class="mezan-auth-cloud__logo" />
                    </a>

                    <div class="mezan-auth-cloud__card">
                        <div class="mezan-auth-cloud__card-head">
                            <h2 class="mezan-auth-cloud__card-title">{{ $title ?? __('Log in') }}</h2>
                            <p class="mezan-auth-cloud__card-sub">{{ __('Enter your details to continue') }}</p>
                        </div>

                        <div class="mezan-auth-cloud__body">
                            {{ $slot }}
                        </div>
                    </div>

                    <p class="mezan-auth-cloud__copy">
                        &copy; {{ date('Y') }} {{ config('brand.footer.owner', $appName) }}. {{ __('All rights reserved.') }}
                    </p>
                </div>
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        <x-geo-banner />

        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
