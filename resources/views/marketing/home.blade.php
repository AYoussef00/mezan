<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
    <head>
        @include('partials.head', ['title' => __('MIZAN — Accounting built for Saudi businesses')])
    </head>
    <body class="mizan-marketing antialiased">
        <div class="mizan-marketing__glow" aria-hidden="true"></div>
        <div class="mizan-marketing__pattern" aria-hidden="true"></div>

        <header class="mizan-marketing__nav">
            <a href="{{ route('home') }}" class="mizan-marketing__brand-mark" aria-label="{{ config('app.name', 'MIZAN') }}">
                <x-app-logo-icon class="mizan-marketing__logo" />
            </a>

            <div class="mizan-marketing__nav-actions">
                <x-language-switcher :except="['fr']" />
                <a href="{{ route('login') }}" class="mizan-marketing__btn mizan-marketing__btn--solid">
                    {{ __('Log in') }}
                </a>
            </div>
        </header>

        <main>
            <section class="mizan-marketing__hero" aria-labelledby="mizan-hero-brand">
                <div class="mizan-marketing__hero-copy">
                    <p id="mizan-hero-brand" class="mizan-marketing__name">MIZAN</p>
                    <h1 class="mizan-marketing__headline">
                        {{ __('Your books stay clear — from quote all the way to cash.') }}
                    </h1>
                    <p class="mizan-marketing__lede">
                        {{ __('Cloud accounting for Saudi companies: sales, purchases, stock, 15% VAT, and reports that help you decide with confidence.') }}
                    </p>
                    <div class="mizan-marketing__cta">
                        <a href="{{ route('login') }}" class="mizan-marketing__btn mizan-marketing__btn--solid mizan-marketing__btn--lg">
                            {{ __('Enter your workspace') }}
                        </a>
                        @if (\Laravel\Fortify\Features::enabled(\Laravel\Fortify\Features::registration()) && (\App\Support\SiteSettings::registrationsEnabled() || ! \App\Models\User::query()->exists()))
                            <a href="{{ route('register') }}" class="mizan-marketing__btn mizan-marketing__btn--ghost mizan-marketing__btn--lg">
                                {{ __('Start free setup') }}
                            </a>
                        @endif
                    </div>
                </div>

                <div class="mizan-marketing__stage" aria-hidden="true">
                    <div class="mizan-marketing__stage-frame">
                        <div class="mizan-marketing__stage-bar">
                            <span></span><span></span><span></span>
                            <em>{{ __('Dashboard · SAR') }}</em>
                        </div>
                        <div class="mizan-marketing__stage-body">
                            <div class="mizan-marketing__stage-side">
                                <div class="mizan-marketing__stage-pill is-active"></div>
                                <div class="mizan-marketing__stage-pill"></div>
                                <div class="mizan-marketing__stage-pill"></div>
                                <div class="mizan-marketing__stage-pill"></div>
                            </div>
                            <div class="mizan-marketing__stage-main">
                                <div class="mizan-marketing__kpi">
                                    <div class="mizan-marketing__kpi-card">
                                        <span>{{ __('Receivables') }}</span>
                                        <strong>١٨٤٬٢٠٠</strong>
                                    </div>
                                    <div class="mizan-marketing__kpi-card">
                                        <span>{{ __('Cash') }}</span>
                                        <strong>٤٢١٬٥٠٠</strong>
                                    </div>
                                    <div class="mizan-marketing__kpi-card">
                                        <span>{{ __('VAT due') }}</span>
                                        <strong>٢٤٬٨١٠</strong>
                                    </div>
                                </div>
                                <div class="mizan-marketing__chart">
                                    <svg viewBox="0 0 320 120" preserveAspectRatio="none">
                                        <path class="mizan-marketing__chart-fill" d="M0,90 C40,80 60,40 100,50 C140,60 160,20 200,30 C240,40 260,70 320,35 L320,120 L0,120 Z" />
                                        <path class="mizan-marketing__chart-line" d="M0,90 C40,80 60,40 100,50 C140,60 160,20 200,30 C240,40 260,70 320,35" />
                                    </svg>
                                </div>
                                <div class="mizan-marketing__rows">
                                    <div></div><div></div><div></div><div></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="mizan-marketing__section" aria-labelledby="mizan-why-title">
                <p class="mizan-marketing__eyebrow">{{ __('Why MIZAN') }}</p>
                <h2 id="mizan-why-title" class="mizan-marketing__section-title">
                    {{ __('Built for the way business actually runs in the Kingdom.') }}
                </h2>
                <p class="mizan-marketing__section-copy">
                    {{ __('No more juggling Excel sheets and WhatsApp invoices. One ledger for sales, purchases, inventory, and VAT — in Saudi Riyal, with Arabic RTL from day one.') }}
                </p>
            </section>

            <section class="mizan-marketing__journey" aria-labelledby="mizan-journey-title">
                <p class="mizan-marketing__eyebrow">{{ __('The sales journey') }}</p>
                <h2 id="mizan-journey-title" class="mizan-marketing__section-title">
                    {{ __('From quote to collection — without losing the thread.') }}
                </h2>
                <ol class="mizan-marketing__steps">
                    <li>
                        <strong>{{ __('Quote') }}</strong>
                        <span>{{ __('Send a clear estimate to your customer and track Pending, Accepted, or Expired.') }}</span>
                    </li>
                    <li>
                        <strong>{{ __('Invoice') }}</strong>
                        <span>{{ __('Convert the quote into an invoice, post it, and your receivables update automatically.') }}</span>
                    </li>
                    <li>
                        <strong>{{ __('Collect') }}</strong>
                        <span>{{ __('Record the receipt, close the invoice, and keep cash flow in front of you.') }}</span>
                    </li>
                </ol>
            </section>

            <section class="mizan-marketing__ksa" aria-labelledby="mizan-ksa-title">
                <p class="mizan-marketing__eyebrow">{{ __('Made for Saudi Arabia') }}</p>
                <h2 id="mizan-ksa-title" class="mizan-marketing__section-title">
                    {{ __('VAT, ZATCA language, and SAR — ready when you are.') }}
                </h2>
                <ul class="mizan-marketing__ksa-list">
                    <li>{{ __('15% VAT setup with payable accounts and tax codes tailored for Saudi filing.') }}</li>
                    <li>{{ __('Company profile with phone, email, address, logo, and social links for your documents.') }}</li>
                    <li>{{ __('Inventory that links purchases to sales so profit is not a guess.') }}</li>
                    <li>{{ __('Arabic interface with full right-to-left layout — natural for your team.') }}</li>
                </ul>
            </section>

            <section class="mizan-marketing__close" aria-labelledby="mizan-close-title">
                <h2 id="mizan-close-title" class="mizan-marketing__close-title">
                    {{ __('Ready to put your books in order?') }}
                </h2>
                <p class="mizan-marketing__close-copy">
                    {{ __('Open MIZAN, set up your company in a few minutes, and start posting with confidence.') }}
                </p>
                <div class="mizan-marketing__cta">
                    <a href="{{ route('login') }}" class="mizan-marketing__btn mizan-marketing__btn--solid mizan-marketing__btn--lg">
                        {{ __('Log in now') }}
                    </a>
                </div>
            </section>
        </main>

        <footer class="mizan-marketing__footer">
            <x-app-footer class="text-xs" />
        </footer>

        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
