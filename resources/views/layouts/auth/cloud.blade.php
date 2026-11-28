@props(['title' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head', ['title' => $title])
    </head>
    <body class="mizan-auth-cloud antialiased">
        <div
            class="mizan-auth-cloud__bg"
            style="background-image: url('/images/auth-login-bg.jpg')"
            aria-hidden="true"
        ></div>
        <div class="mizan-auth-cloud__veil" aria-hidden="true"></div>

        <div class="mizan-auth-cloud__stage">
            <div class="mizan-auth-cloud__panel">
                <a href="{{ route('home') }}" class="mizan-auth-cloud__brand" wire:navigate>
                    @php
                        $loginLogo = (string) (config('brand.logo_dark') ?: config('brand.logo'));
                    @endphp
                    <img
                        src="{{ $loginLogo }}"
                        alt="{{ config('app.name', 'MIZAN') }}"
                        class="mizan-auth-cloud__logo"
                    />
                    <span class="sr-only">{{ config('app.name', 'MIZAN') }}</span>
                </a>

                <p class="mizan-auth-cloud__eyebrow">{{ __('MIZAN Cloud Login') }}</p>

                <div class="mizan-auth-cloud__body">
                    {{ $slot }}
                </div>

                <x-language-switcher class="mizan-auth-cloud__langs" :except="['fr']" />

                <p class="mizan-auth-cloud__copy">
                    &copy; {{ date('Y') }} {{ config('brand.footer.owner', config('app.name', 'MIZAN')) }}. {{ __('All rights reserved.') }}
                </p>
            </div>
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
