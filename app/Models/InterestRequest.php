<?php

namespace App\Models;

use App\Enums\InterestRequestStatus;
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
 * @property string $team_size
 * @property list<string> $needs
 * @property InterestRequestStatus $status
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
        'status',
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
            'status' => InterestRequestStatus::class,
            'reviewed_at' => 'datetime',
        ];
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
