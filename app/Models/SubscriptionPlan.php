<?php

namespace App\Models;

use Database\Factories\SubscriptionPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SubscriptionPlan extends Model
{
    /** @use HasFactory<SubscriptionPlanFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'monthly_price',
        'yearly_price',
        'currency',
        'features',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'yearly_price' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SubscriptionPlan $plan): void {
            if (! filled($plan->slug) && filled($plan->name)) {
                $plan->slug = Str::slug($plan->name);
            }
        });
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return list<string>
     */
    public function featureList(): array
    {
        $features = $this->features;

        if (! is_array($features)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($f) => is_string($f) ? trim($f) : '', $features),
            fn (string $f) => $f !== '',
        ));
    }

    /**
     * Self-serve / free evaluation plan (slug `trial`).
     */
    public function isTrial(): bool
    {
        return $this->slug === 'trial';
    }

    public function formatMonthlyPrice(): string
    {
        return $this->formatMoney((float) $this->monthly_price);
    }

    public function formatYearlyPrice(): string
    {
        return $this->formatMoney((float) $this->yearly_price);
    }

    private function formatMoney(float $amount): string
    {
        $currency = strtoupper((string) $this->currency) ?: 'SAR';

        return number_format($amount, 2).' '.$currency;
    }
}
