@php
    $localeQuery = [\App\Support\Locales::QUERY => app()->getLocale()];
    $loginUrl = route('login', $localeQuery);
    $registerUrl = route('register', $localeQuery);
    $legal = app(\App\Support\Legal\LegalDocuments::class);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('marketing.signup.page_title') }}</title>

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">

    @vite(['resources/css/marketing.css', 'resources/js/marketing.js'])
</head>
<body class="mezan-signup-page overflow-x-clip antialiased">
    @include('marketing.partials.site-header', [
        'loginUrl' => $loginUrl,
        'registerUrl' => $registerUrl,
        'showPromo' => false,
    ])

    <main class="mezan-signup-section">
        <div class="mezan-signup-card">
            {{-- Form column (right in RTL) --}}
            <div class="mezan-signup-form-col">
                <h2 class="mezan-signup-form-title">
                    {{ __('marketing.signup.form_title') }}
                    <span>{{ __('marketing.signup.form_days') }}</span>
                </h2>
                <p class="mezan-signup-form-sub">{{ __('marketing.signup.form_subtitle') }}</p>

                @if (session('status'))
                    <div class="mt-4 rounded-xl border border-primary/30 bg-primary/10 px-4 py-3 text-sm font-medium text-navy">
                        {{ session('status') }}
                    </div>
                @endif

                <form method="POST" action="{{ route('register.store') }}" class="mt-7 flex flex-col gap-4">
                    @csrf

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="register-name" class="mezan-signup-label">
                                {{ __('marketing.signup.name') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-name"
                                name="name"
                                type="text"
                                value="{{ old('name') }}"
                                required
                                autofocus
                                autocomplete="name"
                                placeholder="{{ __('marketing.signup.name_placeholder') }}"
                                @class(['mezan-signup-input', 'mezan-signup-input--error' => $errors->has('name')])
                            >
                            @error('name')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="register-company-name" class="mezan-signup-label">
                                {{ __('marketing.signup.company_name') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-company-name"
                                name="company_name"
                                type="text"
                                value="{{ old('company_name') }}"
                                required
                                autocomplete="organization"
                                placeholder="{{ __('marketing.signup.company_name_placeholder') }}"
                                data-test="register-company-name"
                                @class(['mezan-signup-input', 'mezan-signup-input--error' => $errors->has('company_name')])
                            >
                            @error('company_name')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="register-phone" class="mezan-signup-label">
                                {{ __('marketing.signup.phone') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-phone"
                                name="phone"
                                type="tel"
                                value="{{ old('phone') }}"
                                required
                                autocomplete="tel"
                                dir="ltr"
                                placeholder="{{ __('marketing.signup.phone_placeholder') }}"
                                data-test="register-phone"
                                @class(['mezan-signup-input text-start', 'mezan-signup-input--error' => $errors->has('phone')])
                            >
                            @error('phone')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="register-email" class="mezan-signup-label">
                                {{ __('marketing.signup.email') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-email"
                                name="email"
                                type="email"
                                value="{{ old('email') }}"
                                required
                                autocomplete="email"
                                dir="ltr"
                                placeholder="{{ __('marketing.signup.email_placeholder') }}"
                                @class(['mezan-signup-input text-start', 'mezan-signup-input--error' => $errors->has('email')])
                            >
                            @error('email')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="register-password" class="mezan-signup-label">
                                {{ __('marketing.signup.password') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-password"
                                name="password"
                                type="password"
                                required
                                autocomplete="new-password"
                                placeholder="{{ __('marketing.signup.password_placeholder') }}"
                                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                                @class(['mezan-signup-input', 'mezan-signup-input--error' => $errors->has('password')])
                            >
                            @error('password')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="register-password-confirmation" class="mezan-signup-label">
                                {{ __('marketing.signup.password_confirmation') }} <span class="req">*</span>
                            </label>
                            <input
                                id="register-password-confirmation"
                                name="password_confirmation"
                                type="password"
                                required
                                autocomplete="new-password"
                                placeholder="{{ __('marketing.signup.password_confirmation_placeholder') }}"
                                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                                @class(['mezan-signup-input', 'mezan-signup-input--error' => $errors->has('password_confirmation')])
                            >
                            @error('password_confirmation')
                                <p class="mezan-signup-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="pt-1">
                        <label class="flex cursor-pointer items-start gap-2.5 text-sm leading-6 text-muted-foreground">
                            <input
                                type="checkbox"
                                name="terms"
                                value="1"
                                @checked(old('terms'))
                                required
                                data-test="register-terms"
                                class="mt-1 size-4 shrink-0 rounded border-border accent-primary"
                            >
                            <span>
                                {{ __('marketing.signup.terms_prefix') }}
                                <a href="{{ $legal->url('terms') }}" target="_blank" rel="noopener" class="font-medium text-primary underline underline-offset-4 hover:text-navy">{{ __('Terms of Service') }}</a>
                                {{ __('marketing.signup.terms_and') }}
                                <a href="{{ $legal->url('privacy') }}" target="_blank" rel="noopener" class="font-medium text-primary underline underline-offset-4 hover:text-navy">{{ __('Privacy Policy') }}</a>
                            </span>
                        </label>
                        @error('terms')
                            <p class="mezan-signup-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-turnstile action="register" />

                    <button type="submit" class="mezan-signup-submit mt-1" data-test="register-user-button">
                        {{ __('marketing.signup.submit') }}
                    </button>

                    <p class="mt-1 flex items-center justify-center gap-1.5 text-center text-xs text-muted-foreground">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-3.5 text-primary" aria-hidden="true">
                            <rect width="18" height="11" x="3" y="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                        <span>
                            {{ __('marketing.signup.privacy_note') }}
                            <a href="{{ $legal->url('privacy') }}" target="_blank" rel="noopener" class="font-medium text-primary underline underline-offset-2">{{ __('Privacy Policy') }}</a>
                        </span>
                    </p>
                </form>

                <div class="mt-5 border-t border-border/70 pt-4 text-center text-sm text-muted-foreground">
                    <span>{{ __('marketing.signup.have_account') }}</span>
                    <a href="{{ $loginUrl }}" class="ms-1 font-semibold text-navy underline-offset-4 hover:text-primary hover:underline">{{ __('marketing.log_in') }}</a>
                </div>
            </div>

            {{-- Brand value column (left in RTL) --}}
            <aside class="mezan-signup-side">
                <div>
                    <h1 class="mezan-signup-h1">{{ __('marketing.signup.hero_title') }}</h1>
                    <p class="mezan-signup-h1-sub">{{ __('marketing.signup.hero_subtitle') }}</p>

                    <ul class="mezan-signup-bullets">
                        @foreach (['bullet_1', 'bullet_2', 'bullet_3'] as $bullet)
                            <li class="mezan-signup-bullet">
                                <span class="mezan-signup-bullet-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" class="size-3.5">
                                        <path d="M20 6 9 17l-5-5"/>
                                    </svg>
                                </span>
                                <span>{{ __('marketing.signup.'.$bullet) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <div class="mezan-signup-divider">
                    <p class="mezan-signup-note">{{ __('marketing.signup.hero_note') }}</p>

                    <div class="mezan-signup-trust-list">
                        <div class="mezan-signup-trust-item">
                            <span class="mezan-signup-trust-badge" aria-hidden="true">
                                @include('marketing.partials.icon', ['name' => 'percent', 'class' => 'size-5'])
                            </span>
                            <span>{{ __('marketing.signup.trust_1') }}</span>
                        </div>
                        <div class="mezan-signup-trust-item">
                            <span class="mezan-signup-trust-badge" aria-hidden="true">
                                @include('marketing.partials.icon', ['name' => 'shield-check', 'class' => 'size-5'])
                            </span>
                            <span>{{ __('marketing.signup.trust_2') }}</span>
                        </div>
                        <div class="mezan-signup-trust-item">
                            <span class="mezan-signup-trust-badge" aria-hidden="true">
                                @include('marketing.partials.icon', ['name' => 'check-circle', 'class' => 'size-5'])
                            </span>
                            <span>{{ __('marketing.signup.trust_3') }}</span>
                        </div>
                    </div>
                </div>
            </aside>
        </div>
    </main>

    @include('marketing.partials.site-footer')
</body>
</html>
