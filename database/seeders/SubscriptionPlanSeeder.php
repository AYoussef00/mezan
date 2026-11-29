<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Starter',
                'slug' => 'starter',
                'description' => 'For small businesses getting started.',
                'monthly_price' => 99,
                'yearly_price' => 990,
                'features' => [
                    'Core accounting',
                    'Invoices & estimates',
                    'Basic reports',
                ],
                'sort_order' => 1,
            ],
            [
                'name' => 'Professional',
                'slug' => 'professional',
                'description' => 'For growing teams that need more control.',
                'monthly_price' => 249,
                'yearly_price' => 2490,
                'features' => [
                    'Everything in Starter',
                    'Advanced reports',
                    'Multi-user access',
                    'Priority email support',
                ],
                'sort_order' => 2,
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'description' => 'For organizations that need the full platform.',
                'monthly_price' => 499,
                'yearly_price' => 4990,
                'features' => [
                    'Everything in Professional',
                    'Payroll module',
                    'Dedicated onboarding',
                    'Phone support',
                ],
                'sort_order' => 3,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                [
                    ...$plan,
                    'currency' => 'SAR',
                    'is_active' => true,
                ],
            );
        }
    }
}
