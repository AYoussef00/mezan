<?php

namespace App\Actions\Users;

use App\Enums\AccountSubtype;
use App\Enums\SubscriptionBillingCycle;
use App\Actions\Sales\SaveInvoice;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Posting\InvoicePoster;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Books a posted sales invoice in the operator company when a platform login
 * is assigned a subscription plan — so the sale shows in invoices / P&L / AR.
 *
 * Site-admin only: company owners/members must never bill platform subscriptions.
 */
class BillProvisionedSubscription
{
    public function __construct(
        private readonly SaveInvoice $saveInvoice,
        private readonly InvoicePoster $poster,
    ) {}

    /**
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function handle(
        User $user,
        SubscriptionPlan $plan,
        SubscriptionBillingCycle $cycle,
        Company $company,
        ?string $invoiceDate = null,
    ): Invoice {
        abort_unless(Auth::user()?->site_admin === true, 403);

        $previous = app()->bound('current_company') ? app('current_company') : null;
        app()->instance('current_company', $company);

        try {
            return DB::transaction(function () use ($user, $plan, $cycle, $company, $invoiceDate): Invoice {
                $amount = $cycle === SubscriptionBillingCycle::Monthly
                    ? (float) $plan->monthly_price
                    : (float) $plan->yearly_price;

                if ($amount <= 0) {
                    throw ValidationException::withMessages([
                        'subscription_plan_id' => __('This plan has no price for the selected billing cycle.'),
                    ]);
                }

                $unitPriceCents = (int) round($amount * 100);
                $income = Account::query()
                    ->where('company_id', $company->id)
                    ->where('subtype', AccountSubtype::Income->value)
                    ->orderBy('code')
                    ->first();

                if ($income === null) {
                    throw ValidationException::withMessages([
                        'subscription_plan_id' => __('No income account is available in this organization to book the subscription sale.'),
                    ]);
                }

                $contact = $this->resolveCustomer($user, $company);
                $date = $invoiceDate ?: ($user->subscription_starts_at?->toDateString() ?: now()->toDateString());
                $due = $user->subscription_starts_at?->toDateString() ?: $date;

                $cycleLabel = $cycle->label();
                $description = __('MIZAN subscription — :plan (:cycle)', [
                    'plan' => $plan->name,
                    'cycle' => $cycleLabel,
                ]);

                $invoice = $this->saveInvoice->handle([
                    'contact_id' => $contact->id,
                    'invoice_date' => $date,
                    'due_date' => $due,
                    'memo' => __('Platform subscription for :email', ['email' => $user->email]),
                    'customer_message' => __('Thank you for subscribing to MIZAN.'),
                    'lines' => [[
                        'account_id' => $income->id,
                        'description' => $description,
                        'quantity' => '1',
                        'unit_price_cents' => $unitPriceCents,
                    ]],
                ]);

                $this->poster->post($invoice);

                $user->forceFill([
                    'subscription_invoice_id' => $invoice->id,
                ])->save();

                return $invoice->fresh();
            });
        } finally {
            if ($previous instanceof Company) {
                app()->instance('current_company', $previous);
            } else {
                app()->forgetInstance('current_company');
            }
        }
    }

    private function resolveCustomer(User $user, Company $company): Contact
    {
        $existing = Contact::query()
            ->where('company_id', $company->id)
            ->where('is_customer', true)
            ->where('email', $user->email)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Contact::query()->create([
            'company_id' => $company->id,
            'display_name' => $user->name,
            'email' => $user->email,
            'is_customer' => true,
            'is_vendor' => false,
            'is_employee' => false,
            'is_other_name' => false,
        ]);
    }
}
