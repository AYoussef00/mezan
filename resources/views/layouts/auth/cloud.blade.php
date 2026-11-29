@props(['title' => null])

@php
    $appName = (string) config('app.name', 'MIZAN');
    $brandLogo = (string) (config('brand.logo') ?: config('brand.logo_dark'));
    $brandLogoDark = (string) (config('brand.logo_dark') ?: config('brand.logo'));
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head', ['title' => $title])
    </head>
    <body class="mizan-auth-cloud antialiased">
        <div class="mizan-auth-cloud__shell">
            <aside class="mizan-auth-cloud__brand-panel" aria-hidden="false">
                <div class="mizan-auth-cloud__brand-pattern" aria-hidden="true"></div>
                <div class="mizan-auth-cloud__brand-copy">
                    <a href="{{ route('home') }}" class="mizan-auth-cloud__brand" wire:navigate>
                        <img
                            src="{{ $brandLogoDark }}"
                            alt="{{ $appName }}"
                            class="mizan-auth-cloud__logo mizan-auth-cloud__logo--light"
                        />
                    </a>
                    <p class="mizan-auth-cloud__eyebrow">{{ __('MIZAN Cloud Login') }}</p>
                    <h1 class="mizan-auth-cloud__headline">{{ __('Clarity in the numbers. Confidence in every decision.') }}</h1>
                    <p class="mizan-auth-cloud__lede">{{ __('Sign in to manage accounts, invoices, and reports from one place.') }}</p>
                    <ul class="mizan-auth-cloud__points">
                        <li>{{ __('Cloud accounting built for Saudi businesses') }}</li>
                        <li>{{ __('Invoices, reports, and day-to-day operations') }}</li>
                        <li>{{ __('Arabic-first experience, ready when you are') }}</li>
                    </ul>
                </div>
            </aside>

            <main class="mizan-auth-cloud__stage">
                <div class="mizan-auth-cloud__stage-pattern" aria-hidden="true"></div>

                <div class="mizan-auth-cloud__toolbar">
                    <a href="{{ route('home') }}" class="mizan-auth-cloud__home-link" wire:navigate>{{ __('Back to home') }}</a>
                    <x-language-switcher variant="globe" class="mizan-auth-cloud__langs" :except="['fr']" />
                </div>

                <div class="mizan-auth-cloud__panel">
                    <a href="{{ route('home') }}" class="mizan-auth-cloud__mobile-brand" wire:navigate>
                        <img
                            src="{{ $brandLogo }}"
                            alt="{{ $appName }}"
                            class="mizan-auth-cloud__logo"
                        />
                    </a>

                    <div class="mizan-auth-cloud__card">
                        <div class="mizan-auth-cloud__card-head">
                            <h2 class="mizan-auth-cloud__card-title">{{ $title ?? __('Log in') }}</h2>
                            <p class="mizan-auth-cloud__card-sub">{{ __('Enter your details to continue') }}</p>
                        </div>

                        <div class="mizan-auth-cloud__body">
                            {{ $slot }}
                        </div>
                    </div>

                    <p class="mizan-auth-cloud__copy">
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
