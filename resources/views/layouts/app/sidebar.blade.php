<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head')
    </head>
<body
    class="min-h-screen bg-background"
    @if (auth()->user()?->escape_goes_back) data-escape-back @endif
    data-escape-back-confirm="{{ __('Leave this page? Changes you haven\'t saved will be lost.') }}"
>
        <flux:sidebar sticky collapsible="mobile" class="mezan-sidebar border-e border-sidebar-border bg-sidebar">
            {{-- Company switcher lives outside flux:sidebar.header — that header is a
                 fixed 40px row and was overlapping the tall switcher with Dashboard. --}}
            <div class="mezan-sidebar__brand-block shrink-0">
                <livewire:company-switcher />
            </div>

            <flux:sidebar.header class="lg:hidden">
                <flux:sidebar.collapse class="ms-auto" />
            </flux:sidebar.header>

            {{-- Global search stays available via ⌘K without a visible sidebar bar. --}}
            <livewire:global-search :show-trigger="false" />

            <flux:sidebar.nav>
                <flux:sidebar.group class="grid gap-0.5">
                    <flux:sidebar.item icon="squares-2x2" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="sparkles" :href="route('insights.index')" :current="request()->routeIs('insights.*')" wire:navigate data-test="sidebar-insights">
                        {{ __('Insights') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                <livewire:sidebar-nav />

                <div class="mezan-sidebar__management mt-3 pt-3 border-t border-sidebar-border">
                    <p class="mezan-sidebar__section-label px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider">
                        {{ __('Management') }}
                    </p>
                    <flux:sidebar.group class="grid">
                        @php($currentCompany = auth()->user()?->currentCompany)
                        @if (auth()->user()?->can('access-site-admin') || ($currentCompany && auth()->user()?->can('update', $currentCompany)))
                            <flux:sidebar.item icon="shield-check" :href="route('users.index')" :current="request()->routeIs('users.*')" wire:navigate data-test="sidebar-users">
                                {{ __('Users') }}
                            </flux:sidebar.item>
                        @endif
                        @if ($currentCompany)
                            @can('update', $currentCompany)
                                <flux:sidebar.item icon="building-office-2" :href="route('companies.edit', $currentCompany)" :current="request()->routeIs('companies.edit')" wire:navigate data-test="sidebar-organization">
                                    {{ __('Organization') }}
                                </flux:sidebar.item>
                            @endcan
                        @endif
                        <flux:sidebar.item icon="cog-6-tooth" :href="route('profile.edit')" :current="request()->routeIs('profile.*', 'security.*', 'appearance.*', 'navigation.*', 'user-password.*', 'legal.edit', 'site-analysis.*', 'site-management.*')" wire:navigate data-test="sidebar-settings">
                            {{ __('Settings') }}
                        </flux:sidebar.item>
                        @can('access-site-admin')
                            <flux:sidebar.item icon="wrench-screwdriver" :href="route('admin.dashboard')" :current="request()->routeIs('admin.*')" wire:navigate data-test="sidebar-site-admin">
                                {{ __('Site Admin') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                </div>
            </flux:sidebar.nav>

            <script nonce="{{ Vite::cspNonce() }}">
                (function () {
                    if (window._sidebarGroupsPersistBound) {
                        return;
                    }

                    window._sidebarGroupsPersistBound = true;

                    const cookieName = 'sidebar_groups';
                    const maxAge = 60 * 60 * 24 * 365;

                    function readCookie() {
                        const match = document.cookie
                            .split('; ')
                            .find((row) => row.startsWith(cookieName + '='));

                        if (! match) {
                            return new Set();
                        }

                        const raw = decodeURIComponent(match.slice(cookieName.length + 1));

                        return new Set(raw.split(',').filter(Boolean));
                    }

                    function writeCookie(set) {
                        const value = [...set].join(',');
                        document.cookie = cookieName + '=' + encodeURIComponent(value)
                            + '; path=/; max-age=' + maxAge + '; SameSite=Lax';
                    }

                    document.addEventListener('click', (event) => {
                        const disclosure = event.target.closest('ui-disclosure[data-sidebar-group]');

                        if (! disclosure) {
                            return;
                        }

                        const button = event.target.closest('button');

                        if (! button || button.parentElement !== disclosure) {
                            return;
                        }

                        const key = disclosure.dataset.sidebarGroup;
                        const opened = readCookie();
                        const isCurrentlyOpen = disclosure.hasAttribute('open');

                        if (isCurrentlyOpen) {
                            opened.delete(key);
                        } else {
                            opened.add(key);
                        }

                        writeCookie(opened);
                    }, true);
                })();
            </script>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" :show-company="false" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <a href="{{ route('dashboard') }}" wire:navigate class="ms-1 flex items-center">
                <x-app-logo />
            </a>

            <flux:spacer />

            @php($supportEnabled = (bool) config('support.enabled'))
            @php($supportUnread = $supportEnabled ? auth()->user()->unreadSupportRepliesCount() : 0)
            <flux:dropdown position="top" align="end">
                <div class="relative">
                    <flux:profile
                        :initials="auth()->user()->initials()"
                        icon-trailing="chevron-down"
                    />
                    @if ($supportUnread)
                        <span class="absolute end-6 top-1 size-2.5 rounded-full bg-sky-500 ring-2 ring-background" data-test="support-unread-indicator-mobile"></span>
                    @endif
                </div>

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('docs.getting-started')" icon="book-open" wire:navigate>
                            {{ __('Documentation') }}
                        </flux:menu.item>
                        @if ($supportEnabled)
                            <flux:menu.item :href="route('support.index')" icon="lifebuoy" wire:navigate data-test="support-link-mobile">
                                {{ __('Support') }}
                                @if ($supportUnread)
                                    <flux:badge size="sm" color="sky" class="ms-auto">{{ $supportUnread }}</flux:badge>
                                @endif
                            </flux:menu.item>
                        @endif
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                        @can('access-site-admin')
                            <flux:menu.item :href="route('admin.dashboard')" icon="shield-check" wire:navigate>
                                {{ __('Site Admin') }}
                            </flux:menu.item>
                        @endcan
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>


        {{ $slot }}

        @auth
            @if (auth()->user()->site_admin && auth()->user()->assistant_enabled)
                <livewire:platform-assistant />
            @endif
        @endauth

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
