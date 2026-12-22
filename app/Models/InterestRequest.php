<?php

namespace App\Models;

use App\Enums\InterestRequestStatus;
use App\Support\Marketing\CampaignCatalog;
use Database\Factories\InterestRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A signup / interest lead submitted from the public marketing form.
 * Platform-level and not company-scoped — Site Admins only.
 *
 * @property int $id
 * @property string $name
 * @property string $company_name
 * @property string $phone
 * @property string $email
 * @property string $activity
 * @property string|null $team_size
 * @property list<string>|null $needs
 * @property array<string, string>|null $details
 * @property array<string, string>|null $attribution
 * @property InterestRequestStatus $status
 * @property string $source
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class InterestRequest extends Model
{
    /** @use HasFactory<InterestRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'company_name',
        'phone',
        'email',
        'activity',
        'team_size',
        'needs',
        'details',
        'attribution',
        'status',
        'source',
        'ip_address',
        'user_agent',
        'reviewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'needs' => 'array',
            'details' => 'array',
            'attribution' => 'array',
            'status' => InterestRequestStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function campaign(): ?string
    {
        return CampaignCatalog::exists($this->source ?? '') ? $this->source : null;
    }

    /**
     * One-line summary of what the lead told us, localized for the admin list.
     */
    public function summary(): string
    {
        $campaign = $this->campaign();
        if ($campaign === null) {
            return trim($this->activity.' · '.$this->team_size, ' ·');
        }

        return collect(CampaignCatalog::describe($campaign, $this->activity, $this->details ?? []))
            ->filter()
            ->implode(' · ');
    }

    public function markReviewed(): void
    {
        if ($this->status === InterestRequestStatus::Closed) {
            return;
        }

        $this->forceFill([
            'status' => InterestRequestStatus::Reviewed,
            'reviewed_at' => $this->reviewed_at ?? now(),
        ])->save();
    }

    public function markClosed(): void
    {
        $this->forceFill([
            'status' => InterestRequestStatus::Closed,
            'reviewed_at' => $this->reviewed_at ?? now(),
        ])->save();
    }

    public function markNew(): void
    {
        $this->forceFill([
            'status' => InterestRequestStatus::New,
            'reviewed_at' => null,
        ])->save();
    }

    public static function newCount(): int
    {
        try {
            if (! Schema::hasTable((new static)->getTable())) {
                return 0;
            }

            return static::query()->where('status', InterestRequestStatus::New)->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
