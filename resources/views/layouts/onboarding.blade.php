<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900">
        <div class="flex min-h-svh flex-col items-center gap-6 p-4 md:p-8">
            <header class="flex w-full max-w-5xl items-center justify-between gap-4">
                <a href="{{ route('home') }}" class="flex items-center gap-2 font-medium" wire:navigate>
                    <x-app-logo-icon class="text-[1.3rem]" />
                    <span class="sr-only">{{ config('app.name', 'MEZAN') }}</span>
                </a>

                @auth
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <flux:button type="submit" variant="ghost" size="sm" icon="arrow-right-start-on-rectangle" data-test="onboarding-logout">
                            {{ __('Log out') }}
                        </flux:button>
                    </form>
                @endauth
            </header>

            <div class="w-full max-w-5xl">
                {{ $slot }}
            </div>

            <x-app-footer class="mt-auto pt-4 text-center text-xs" />
        </div>

        @if (request()->routeIs('welcome.create-company', 'companies.setup') && auth()->user()?->site_admin && auth()->user()?->assistant_enabled)
            <livewire:platform-assistant />
        @endif

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
