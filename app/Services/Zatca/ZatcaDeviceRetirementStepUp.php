<?php

namespace App\Services\Zatca;

use App\Enums\AuditAction;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\AccountingAuditRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Throwable;

/**
 * Fresh authentication before a Production device is retired: the current
 * password, plus a two-factor code that has not been used before when
 * two-factor is enabled. Rate limited, every failure audited, and any
 * verification or cache failure refuses the retirement.
 */
class ZatcaDeviceRetirementStepUp
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900;

    public function __construct(private readonly AccountingAuditRecorder $audit) {}

    /**
     * @return 'password'|'password_and_two_factor'
     */
    public function verify(Company $company, User $actor, string $password, ?string $code): string
    {
        $throttleKey = 'zatca-device-retirement-stepup:'.$company->id.':'.$actor->id;

        $audit = fn (string $failed) => DB::transaction(fn () => $this->audit->record($company->id, AuditAction::ZatcaProductionDeviceStepUpFailed, $company, [
            'user_id' => $actor->id,
            'failed' => $failed,
        ]));

        $limiter = function (callable $call) use ($company, $actor) {
            try {
                return $call();
            } catch (Throwable $e) {
                Log::warning('ZATCA device retirement step-up rate limiter unavailable', [
                    'company_id' => $company->id,
                    'user_id' => $actor->id,
                    'exception' => $e::class,
                ]);

                throw ValidationException::withMessages([
                    'retire_password' => __('Verification is unavailable right now. Try again later.'),
                ]);
            }
        };

        if ($limiter(fn () => RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS))) {
            $audit('throttled');

            throw ValidationException::withMessages([
                'retire_password' => __('Too many attempts. Try again in :minutes minutes.', [
                    'minutes' => (int) ceil($limiter(fn () => RateLimiter::availableIn($throttleKey)) / 60),
                ]),
            ]);
        }

        $failed = function (string $field, string $message) use ($audit, $throttleKey, $limiter): never {
            $limiter(fn () => RateLimiter::hit($throttleKey, self::DECAY_SECONDS));
            $audit($field);

            throw ValidationException::withMessages([$field => $message]);
        };

        if ($password === '' || ! Hash::check($password, (string) $actor->getAuthPassword())) {
            $failed('retire_password', __('The password is incorrect.'));
        }

        if (! $actor->hasEnabledTwoFactorAuthentication()) {
            $limiter(fn () => RateLimiter::clear($throttleKey));

            return 'password';
        }

        try {
            $valid = filled($code) && $this->verifyTwoFactorCode(
                Fortify::currentEncrypter()->decrypt($actor->two_factor_secret),
                (string) $code,
            );
        } catch (Throwable $e) {
            Log::warning('ZATCA device retirement step-up could not verify the two-factor code', [
                'company_id' => $company->id,
                'user_id' => $actor->id,
                'exception' => $e::class,
            ]);
            $failed('retire_two_factor_code', __('The two-factor code could not be verified right now. Try again later.'));
        }

        if (! $valid) {
            $failed('retire_two_factor_code', __('The two-factor code is invalid.'));
        }

        $limiter(fn () => RateLimiter::clear($throttleKey));

        return 'password_and_two_factor';
    }

    /**
     * Fortify's TOTP check, failing closed: when the replay record cannot be
     * read or written the code is refused, never accepted twice. Shares
     * Fortify's cache key, so a code used to sign in cannot be reused here.
     */
    private function verifyTwoFactorCode(string $secret, string $code): bool
    {
        $engine = app(Google2FA::class);
        if (is_int($window = config('fortify-options.two-factor-authentication.window'))) {
            $engine->setWindow($window);
        }

        $key = 'fortify.2fa_timestep.'.hash_hmac('sha256', $secret, (string) config('app.key'));
        $last = Cache::get($key);

        $timestamp = $engine->verifyKeyNewer($secret, $code, is_int($last) ? $last : 0);
        if ($timestamp === false) {
            return false;
        }

        if (! Cache::put($key, $timestamp, ($engine->getWindow() * 2 + 1) * $engine->getKeyRegeneration())) {
            throw new RuntimeException('Two-factor replay record was not stored.');
        }

        return true;
    }
}
