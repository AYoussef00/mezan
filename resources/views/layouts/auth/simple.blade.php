<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head')
    </head>
    <body class="auth-brand min-h-screen bg-white antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900">
        <div class="bg-background flex min-h-svh flex-col items-center justify-center gap-6 p-6 md:p-10">
            <div class="flex w-full max-w-sm flex-col gap-2">
                <a href="{{ route('home') }}" class="flex flex-col items-center gap-2 font-medium" wire:navigate>
                    <x-app-logo-icon class="h-14 w-auto max-w-[220px] object-contain" />
                    <span class="sr-only">{{ config('app.name', 'MIZAN') }}</span>
                </a>
                <div class="flex flex-col gap-6">
                    {{ $slot }}
                </div>
                <x-language-switcher class="mt-2" :except="['fr']" />
                <x-app-footer class="mt-2 text-center text-xs" />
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
