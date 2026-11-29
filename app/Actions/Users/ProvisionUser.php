<?php

namespace App\Actions\Users;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Enums\SubscriptionBillingCycle;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Create a platform login for someone who will set up their own company.
 *
 * Site-admin only — company owners/admins cannot provision platform logins or
 * bill subscription plans. The Livewire pages also self-gate, and these actions
 * refuse non–site-admins even if called directly.
 *
 * Unlike invitations (which attach membership and skip the wizard) and
 * UserFactory (which auto-creates a personal company), this leaves the user
 * with no company so EnsureUserHasCompany / login redirects send them to
 * the setup wizard on first sign-in.
 *
 * Every provisioned login must be tied to an active subscription plan with
 * start and end dates — expired accounts are held on the renew screen.
 * A posted sales invoice is booked in the operator company for the plan price.
 */
class ProvisionUser
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        private readonly BillProvisionedSubscription $biller,
    ) {}

    /**
     * @param  array{
     *     name: string,
     *     email: string,
     *     password: string,
     *     password_confirmation?: string,
     *     subscription_plan_id: int|string,
     *     subscription_starts_at: string,
     *     subscription_ends_at: string,
     *     billing_cycle: string
     * }  $input
     * @param  Company  $billingCompany  Organization books that record the sale
     *
     * @throws ValidationException
     */
    public function handle(array $input, Company $billingCompany): User
    {
        abort_unless(Auth::user()?->site_admin === true, 403);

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
            'billing_cycle' => ['required', Rule::enum(SubscriptionBillingCycle::class)],
        ])->validate();

        $plan = SubscriptionPlan::query()->findOrFail((int) $validated['subscription_plan_id']);
        $cycle = SubscriptionBillingCycle::from($validated['billing_cycle']);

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
            'subscription_plan_id' => $plan->id,
            'subscription_starts_at' => $validated['subscription_starts_at'],
            'subscription_ends_at' => $validated['subscription_ends_at'],
        ])->save();

        $legal = app(LegalDocuments::class);
        $legal->record($user, $legal->requiring()->pluck('key')->all());

        $this->biller->handle(
            user: $user->fresh(),
            plan: $plan,
            cycle: $cycle,
            company: $billingCompany,
            invoiceDate: $validated['subscription_starts_at'],
        );

        return $user->fresh();
    }
}
