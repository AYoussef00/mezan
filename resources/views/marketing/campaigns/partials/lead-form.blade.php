@php
    /**
     * @var string $campaign
     * @var array<string, string> $statuses
     * @var array<string, string> $activities
     * @var array<string, string> $sizes
     * @var array<string, mixed>|null $offer
     */
    $adsId = trim((string) config('seo.google_ads_id'));
    $adsLabel = trim((string) config('seo.google_ads_lead_label'));
    $sendTo = $adsId !== '' && $adsLabel !== '' && trim((string) config('seo.google_tag_manager_id')) === '' ? $adsId.'/'.$adsLabel : '';
    $termsLink = '<a href="'.e($termsUrl).'" target="_blank" rel="noopener" class="font-semibold text-primary underline-offset-4 hover:underline">'.e(__('campaigns.layout.terms')).'</a>';
    $privacyLink = '<a href="'.e($privacyUrl).'" target="_blank" rel="noopener" class="font-semibold text-primary underline-offset-4 hover:underline">'.e(__('campaigns.layout.privacy')).'</a>';
    $required = '<span class="text-destructive" aria-hidden="true">*</span>';
@endphp

<div class="mezan-campaign-form-panel" id="lead">
    @if ($offer)
        <div class="border-b border-border pb-6 text-center">
            @if ($offer['badge'] !== '')
                <span class="mezan-campaign-pill mezan-campaign-pill--soft">{{ $offer['badge'] }}</span>
            @endif
            <p class="mt-3 font-display text-xl font-bold text-navy sm:text-2xl">{{ $offer['headline'] }}</p>
            @if ($offer['note'] !== '')
                <p class="mt-2 text-sm text-muted-foreground">{{ $offer['note'] }}</p>
            @elseif ($offer['ends_at'])
                <p class="mt-2 text-sm text-muted-foreground">{{ __('campaigns.offer.ends', ['date' => $offer['ends_at']->locale(app()->getLocale())->isoFormat('D MMMM YYYY')]) }}</p>
            @endif
        </div>
    @endif

    <div data-campaign-success class="flex min-h-[420px] flex-col items-center justify-center py-8 text-center" hidden>
        <span class="grid size-16 place-items-center rounded-full bg-primary/10 text-primary">
            @include('marketing.partials.icon', ['name' => 'check-circle', 'class' => 'size-8'])
        </span>
        <h2 class="mt-6 font-display text-2xl font-bold text-navy">{{ __('campaigns.form.success_title') }}</h2>
        <p class="mt-3 max-w-sm leading-8 text-muted-foreground" data-success-body data-template="{{ __('campaigns.form.success_body', ['phone' => '__PHONE__']) }}"></p>
        @if ($trialUrl)
            <p class="mt-6 max-w-sm text-sm text-muted-foreground">{{ __('campaigns.form.success_trial_hint') }}</p>
            <a href="{{ $trialUrl }}" data-mezan-cta="campaign_success_trial" class="mezan-campaign-button mt-3">{{ __('campaigns.form.success_trial') }}</a>
        @endif
    </div>

    <form
        data-campaign-form
        action="{{ route('campaigns.leads.store', $campaign) }}"
        method="post"
        class="{{ $offer ? 'pt-6' : '' }} space-y-4"
        novalidate
        data-campaign="{{ $campaign }}"
        data-send-to="{{ $sendTo }}"
        data-msg-generic="{{ __('campaigns.form.errors.generic') }}"
        data-msg-csrf="{{ __('campaigns.form.errors.csrf') }}"
        data-msg-throttle="{{ __('campaigns.form.errors.throttle') }}"
        data-msg-choose="{{ __('campaigns.form.errors.choose') }}"
        data-msg-first-name="{{ __('campaigns.form.errors.first_name') }}"
        data-msg-last-name="{{ __('campaigns.form.errors.last_name') }}"
        data-msg-phone="{{ __('campaigns.form.errors.phone') }}"
        data-msg-email="{{ __('campaigns.form.errors.email') }}"
        data-msg-company="{{ __('campaigns.form.errors.company') }}"
        data-msg-consent="{{ __('campaigns.form.errors.consent') }}"
        data-submitting="{{ __('campaigns.form.submitting') }}"
    >
        <p class="text-sm text-muted-foreground">{{ __('campaigns.form.intro') }}</p>

        <div class="mezan-campaign-field">
            <label for="lead-business-status">{{ __('campaigns.form.business_status') }} {!! $required !!}</label>
            <select id="lead-business-status" name="business_status" required>
                <option value="">{{ __('campaigns.form.choose') }}</option>
                @foreach ($statuses as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <p class="mezan-campaign-error" data-error-for="business_status" hidden></p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="mezan-campaign-field">
                <label for="lead-first-name">{{ __('campaigns.form.first_name') }} {!! $required !!}</label>
                <input id="lead-first-name" name="first_name" type="text" autocomplete="given-name" placeholder="{{ __('campaigns.form.first_name_placeholder') }}" maxlength="60" required>
                <p class="mezan-campaign-error" data-error-for="first_name" hidden></p>
            </div>
            <div class="mezan-campaign-field">
                <label for="lead-last-name">{{ __('campaigns.form.last_name') }} {!! $required !!}</label>
                <input id="lead-last-name" name="last_name" type="text" autocomplete="family-name" placeholder="{{ __('campaigns.form.last_name_placeholder') }}" maxlength="60" required>
                <p class="mezan-campaign-error" data-error-for="last_name" hidden></p>
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="mezan-campaign-field">
                <label for="lead-phone">{{ __('campaigns.form.phone') }} {!! $required !!}</label>
                <div class="mezan-campaign-phone" dir="ltr">
                    <select name="phone_country" aria-label="{{ __('campaigns.form.phone_country') }}" autocomplete="tel-country-code">
                        @foreach (\App\Support\Marketing\CampaignCatalog::PHONE_COUNTRIES as $code => $country)
                            <option value="{{ $code }}" data-dial="+{{ $country['dial'] }}" data-pattern="{{ trim($country['pattern'], '/') }}" title="{{ __('campaigns.form.countries.'.$code) }}" @selected($code === 'SA')>+{{ $country['dial'] }}</option>
                        @endforeach
                    </select>
                    <input id="lead-phone" name="phone" type="tel" inputmode="numeric" autocomplete="tel-national" placeholder="{{ __('campaigns.form.phone_placeholder') }}" maxlength="20" required>
                </div>
                <p class="mezan-campaign-error" data-error-for="phone" hidden></p>
            </div>
            <div class="mezan-campaign-field">
                <label for="lead-email">{{ __('campaigns.form.email') }} {!! $required !!}</label>
                <input id="lead-email" name="email" type="email" dir="ltr" autocomplete="email" placeholder="{{ __('campaigns.form.email_placeholder') }}" maxlength="255" required>
                <p class="mezan-campaign-error" data-error-for="email" hidden></p>
            </div>
        </div>

        <div class="mezan-campaign-field">
            <label for="lead-company">{{ __('campaigns.form.company') }} {!! $required !!}</label>
            <input id="lead-company" name="company" type="text" autocomplete="organization" placeholder="{{ __('campaigns.form.company_placeholder') }}" maxlength="160" required>
            <p class="mezan-campaign-error" data-error-for="company" hidden></p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="mezan-campaign-field">
                <label for="lead-activity">{{ $activityLabel }} {!! $required !!}</label>
                <select id="lead-activity" name="activity" required>
                    <option value="">{{ __('campaigns.form.choose') }}</option>
                    @foreach ($activities as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                <p class="mezan-campaign-error" data-error-for="activity" hidden></p>
            </div>
            <div class="mezan-campaign-field">
                <label for="lead-size">{{ $sizeLabel }} {!! $required !!}</label>
                <select id="lead-size" name="size" required>
                    <option value="">{{ __('campaigns.form.choose') }}</option>
                    @foreach ($sizes as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                <p class="mezan-campaign-error" data-error-for="size" hidden></p>
            </div>
        </div>

        <div class="mezan-campaign-honeypot" aria-hidden="true">
            <label for="lead-website">Website</label>
            <input id="lead-website" name="website" type="text" tabindex="-1" autocomplete="off">
        </div>

        <div>
            <label class="flex items-start gap-3 text-sm text-navy">
                <input type="checkbox" name="consent" value="1" class="mezan-campaign-check" required>
                <span>{!! __('campaigns.form.consent', ['terms' => $termsLink]) !!} {!! $required !!}</span>
            </label>
            <p class="mezan-campaign-error" data-error-for="consent" hidden></p>
        </div>

        <button type="submit" class="mezan-campaign-button w-full" data-mezan-cta="campaign_submit">
            <span data-submit-label>{{ __('campaigns.form.submit') }}</span>
            @include('marketing.partials.icon', ['name' => app()->getLocale() === 'ar' ? 'arrow-left' : 'arrow-right', 'class' => 'size-4'])
        </button>
        <p class="mezan-campaign-error text-center" data-error-for="form" role="alert" hidden></p>

        <p class="flex items-center justify-center gap-2 text-sm font-medium text-primary">
            @include('marketing.partials.icon', ['name' => 'clock', 'class' => 'size-4'])
            {{ __('campaigns.form.reply') }}
        </p>
        <p class="text-xs leading-6 text-muted-foreground">{!! __('campaigns.form.privacy_note', ['privacy' => $privacyLink]) !!}</p>
    </form>
</div>
