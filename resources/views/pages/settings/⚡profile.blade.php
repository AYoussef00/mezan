<?php

use App\Concerns\ProfileValidationRules;
use App\Enums\Country;
use App\Models\Company;
use App\Support\Locales;
/* @chisel-email-verification */
use Illuminate\Contracts\Auth\MustVerifyEmail;
/* @end-chisel-email-verification */
use Flux\Flux;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';
    public string $locale = '';
    public string $country = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $user = Auth::user();
        $this->name = $user->name;
        $this->email = $user->email;
        $this->locale = $user->locale ?? '';
        $this->country = (string) ($user->currentCompany?->address_country ?? '');
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $company = $user->currentCompany;

        if ($company !== null && $user->can('update', $company)) {
            $this->validate([
                'country' => ['required', Rule::in(array_map(fn (Country $country) => $country->value, Country::cases()))],
            ]);
        }

        $validated = $this->validate($this->profileRules($user->id));
        $validated['locale'] = filled($validated['locale'] ?? null) ? $validated['locale'] : null;

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $localeChanged = $user->isDirty('locale');

        $user->save();

        $countryChanged = $this->saveCompanyCountry($user->currentCompany);

        Locales::apply($user->locale ?? (string) config('app.default_locale', 'en'));

        Flux::toast(variant: 'success', text: __('Profile updated.'));

        // Full reload so <html dir>, translations, and jurisdiction menus switch together.
        if ($localeChanged || $countryChanged) {
            $this->redirect(route('profile.edit'), navigate: false);
        }
    }

    /**
     * The open organization's country. Saudi Arabia is what reveals ZATCA in settings.
     */
    private function saveCompanyCountry(?Company $company): bool
    {
        $user = Auth::user();

        if ($company === null || ! $user->can('update', $company)) {
            return false;
        }

        $this->validate([
            'country' => ['required', Rule::in(array_map(fn (Country $country) => $country->value, Country::cases()))],
        ]);

        $country = Country::from($this->country);
        $region = $company->address_region;
        $regions = $country->regions();

        if (filled($region) && $regions !== [] && ! array_key_exists((string) $region, $regions)) {
            $region = null;
        }

        if ($company->address_country === $country->value && $company->address_region === $region) {
            return false;
        }

        $company->update([
            'address_country' => $country->value,
            'address_region' => $region,
        ]);

        return $company->wasChanged('address_country');
    }

    /* @chisel-email-verification */
    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
    /* @end-chisel-email-verification */
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name, email address, and system language')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                {{-- @chisel-email-verification --}}
                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
                {{-- @end-chisel-email-verification --}}
            </div>

            @if (auth()->user()?->currentCompany && auth()->user()->can('update', auth()->user()->currentCompany))
                <flux:select
                    wire:model="country"
                    :label="__('Country')"
                    :description="__('The country of the organization you are working in. Saudi Arabia shows ZATCA e-invoicing in these settings.')"
                    data-test="profile-company-country"
                >
                    @foreach (Country::options() as $option)
                        <flux:select.option :value="$option['value']">{{ $option['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <flux:select
                wire:model="locale"
                :label="__('System language')"
                :description="__('The language of the staff app. Arabic also switches the layout to right-to-left. Invoices sent to customers use each customer\'s document language.')"
                data-test="profile-locale-select"
            >
                <flux:select.option value="">{{ __('Default (:locale)', ['locale' => Locales::label(config('app.default_locale'))]) }}</flux:select.option>
                @foreach (Locales::options() as $code => $label)
                    <flux:select.option :value="$code">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        {{-- @chisel-email-verification --}}
        @if ($this->showDeleteUser)
        {{-- @end-chisel-email-verification --}}
            <livewire:pages::settings.delete-user-form />
        {{-- @chisel-email-verification --}}
        @endif
        {{-- @end-chisel-email-verification --}}
    </x-pages::settings.layout>
</section>
