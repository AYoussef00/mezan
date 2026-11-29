<?php

namespace App\Actions\Users;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Create a platform login for someone who will set up their own company.
 *
 * Unlike invitations (which attach membership and skip the wizard) and
 * UserFactory (which auto-creates a personal company), this leaves the user
 * with no company so EnsureUserHasCompany / login redirects send them to
 * the setup wizard on first sign-in.
 *
 * Every provisioned login must be tied to an active subscription plan with
 * start and end dates — expired accounts are held on the renew screen.
 */
class ProvisionUser
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * @param  array{
     *     name: string,
     *     email: string,
     *     password: string,
     *     password_confirmation?: string,
     *     subscription_plan_id: int|string,
     *     subscription_starts_at: string,
     *     subscription_ends_at: string
     * }  $input
     *
     * @throws ValidationException
     */
    public function handle(array $input): User
    {
        $validated = Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'subscription_plan_id' => [
                'required',
                'integer',
                Rule::exists('subscription_plans', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'subscription_starts_at' => ['required', 'date'],
            'subscription_ends_at' => ['required', 'date', 'after_or_equal:subscription_starts_at'],
        ])->validate();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);

        // Admin-provisioned accounts are ready to sign in and complete
        // onboarding without bouncing through email verification first.
        // Subscription columns are not mass-assignable.
        $user->forceFill([
            'email_verified_at' => now(),
            'subscription_plan_id' => (int) $validated['subscription_plan_id'],
            'subscription_starts_at' => $validated['subscription_starts_at'],
            'subscription_ends_at' => $validated['subscription_ends_at'],
        ])->save();

        $legal = app(LegalDocuments::class);
        $legal->record($user, $legal->requiring()->pluck('key')->all());

        return $user;
    }
}
