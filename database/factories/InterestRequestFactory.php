<?php

namespace Database\Factories;

use App\Enums\InterestRequestStatus;
use App\Models\InterestRequest;
use App\Support\InterestRequestOptions;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InterestRequest>
 */
class InterestRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'company_name' => fake()->company(),
            'phone' => '05'.fake()->numerify('########'),
            'email' => fake()->unique()->safeEmail(),
            'activity' => fake()->randomElement(InterestRequestOptions::ACTIVITIES),
            'team_size' => fake()->randomElement(InterestRequestOptions::TEAM_SIZES),
            'needs' => fake()->randomElements(InterestRequestOptions::NEEDS, fake()->numberBetween(1, 3)),
            'status' => InterestRequestStatus::New,
            'ip_address' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'reviewed_at' => null,
        ];
    }

    public function reviewed(): static
    {
        return $this->state(fn () => [
            'status' => InterestRequestStatus::Reviewed,
            'reviewed_at' => now(),
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => InterestRequestStatus::Closed,
            'reviewed_at' => now(),
        ]);
    }
}
