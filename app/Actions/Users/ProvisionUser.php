<?php

namespace App\Actions\Users;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Create a platform login for someone who will set up their own company.
 *
 * Unlike invitations (which attach membership and skip the wizard) and
 * UserFactory (which auto-creates a personal company), this leaves the user
 * with no company so EnsureUserHasCompany / login redirects send them to
 * the setup wizard on first sign-in.
 */
class ProvisionUser
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * @param  array{name: string, email: string, password: string, password_confirmation?: string}  $input
     *
     * @throws ValidationException
     */
    public function handle(array $input): User
    {
        $validated = Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);

        // Admin-provisioned accounts are ready to sign in and complete
        // onboarding without bouncing through email verification first.
        $user->forceFill(['email_verified_at' => now()])->save();

        $legal = app(LegalDocuments::class);
        $legal->record($user, $legal->requiring()->pluck('key')->all());

        return $user;
    }
}
