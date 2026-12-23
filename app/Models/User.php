<?php

namespace App\Models;

use App\Concerns\HasCompanies;
use App\Enums\CalculatorMode;
use App\Support\Locales;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

// `site_admin` (privilege flag), `current_company_id` (tenant pointer) and the
// `disabled_*` lockout columns are deliberately NOT mass-assignable — they are
// set via forceFill in the few server-controlled spots (CreateNewUser,
// switchCompany, the site admin portal) so a stray update($validated) can never
// escalate a user, move them between tenants, or unlock a disabled account.
#[Fillable(['name', 'email', 'phone', 'password', 'calculator_mode', 'locale', 'show_daily_insights', 'escape_goes_back'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'assistant_setup'])]
/**
 * @property array<string, mixed>|null $assistant_setup
 */
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasCompanies, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'calculator_mode' => CalculatorMode::Standard->value,
        'show_daily_insights' => true,
        'escape_goes_back' => true,
        'assistant_enabled' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'calculator_mode' => CalculatorMode::class,
            'show_daily_insights' => 'boolean',
            'escape_goes_back' => 'boolean',
            'assistant_enabled' => 'boolean',
            'assistant_generation' => 'integer',
            'assistant_setup' => 'encrypted:array',
            'site_admin' => 'boolean',
            'platform_owner' => 'boolean',
            'disabled_at' => 'datetime',
            'subscription_starts_at' => 'date',
            'subscription_ends_at' => 'date',
        ];
    }

    /**
     * Whether a site admin has locked this account out of the platform.
     *
     * Enforced by the EnsureUserIsActive middleware (existing sessions) and the
     * EnsureUserIsNotDisabled login-pipeline step (new sign-ins).
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * The plan currently assigned to this login (nullable for site admins /
     * grandfathered accounts without a plan yet).
     *
     * @return BelongsTo<SubscriptionPlan, $this>
     */
    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    /**
     * The most recent platform-subscription sales invoice booked for this login.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function subscriptionInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'subscription_invoice_id');
    }

    /**
     * Whether this account must renew before using the app.
     *
     * Site admins are never gated. Users with no end date are treated as
     * unassigned/legacy and are not blocked here — provisioning requires a
     * plan + dates for new accounts.
     */
    public function isPlatformOwner(): bool
    {
        return (bool) $this->platform_owner;
    }

    public function isSiteAdmin(): bool
    {
        return (bool) ($this->site_admin || $this->platform_owner);
    }

    public function platformRole(): \App\Enums\PlatformRole
    {
        if ($this->platform_owner) {
            return \App\Enums\PlatformRole::PlatformOwner;
        }

        if ($this->site_admin) {
            return \App\Enums\PlatformRole::SiteAdmin;
        }

        return \App\Enums\PlatformRole::User;
    }

    public function subscriptionRequiresRenewal(): bool
    {
        if ($this->isSiteAdmin()) {
            return false;
        }

        if ($this->subscription_ends_at === null) {
            return false;
        }

        /** @var Carbon $ends */
        $ends = $this->subscription_ends_at;

        // Inclusive of the end date: access remains valid through that calendar day.
        return $ends->copy()->endOfDay()->isPast();
    }

    public function subscriptionIsActive(): bool
    {
        return ! $this->subscriptionRequiresRenewal();
    }

    /**
     * Assigned the free trial plan (slug `trial`), regardless of expiry.
     */
    public function isOnTrial(): bool
    {
        return $this->subscriptionPlan?->isTrial() === true;
    }

    /**
     * Assigned a non-trial subscription plan (paid package).
     */
    public function isPayingSubscriber(): bool
    {
        return $this->subscription_plan_id !== null && ! $this->isOnTrial();
    }

    /**
     * The user's legal-document acceptances (one row per accepted version).
     *
     * @return HasMany<LegalAcceptance, $this>
     */
    public function legalAcceptances(): HasMany
    {
        return $this->hasMany(LegalAcceptance::class);
    }

    /**
     * Devices the user marked "trusted" on the two-factor challenge so future
     * logins skip the 2FA prompt until each row expires.
     *
     * @return HasMany<TwoFactorRememberedDevice, $this>
     */
    public function twoFactorRememberedDevices(): HasMany
    {
        return $this->hasMany(TwoFactorRememberedDevice::class);
    }

    /**
     * Devices this user has logged in from (new-device detection).
     *
     * @return HasMany<LoginDevice, $this>
     */
    public function loginDevices(): HasMany
    {
        return $this->hasMany(LoginDevice::class);
    }

    /**
     * Support tickets this user has opened.
     *
     * @return HasMany<SupportTicket, $this>
     */
    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    /**
     * Number of unread Site Admin replies across this user's tickets — the count
     * shown as the "(1)" badge in the user menu.
     */
    public function unreadSupportRepliesCount(): int
    {
        return SupportTicketMessage::query()
            ->where('from_admin', true)
            ->whereNull('read_at')
            ->whereHas('ticket', fn ($q) => $q->where('user_id', $this->getKey()))
            ->count();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    /**
     * The language Laravel renders this user's notifications in: their interface
     * language, or the app default when they haven't picked one.
     */
    public function preferredLocale(): string
    {
        return Locales::isSupported($this->locale)
            ? $this->locale
            : Locales::canonicalize((string) config('app.default_locale', 'en'));
    }
}
