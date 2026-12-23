<?php

namespace App\Models;

use App\Enums\ZatcaEvidenceType;
use App\Enums\ZatcaRegulatoryPhase;
use App\Enums\ZatcaRegulatoryRecordStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One version of a company's ZATCA regulatory phase. What a record says never
 * changes once written; a correction is a new version. Only the review status
 * moves, forward only: pending to verified or rejected, verified to superseded.
 *
 * @property int $id
 * @property int $company_id
 * @property int $version
 * @property int|null $supersedes_id
 * @property ZatcaRegulatoryPhase $regulatory_phase
 * @property CarbonImmutable|null $phase_2_enforcement_date
 * @property string|null $phase_2_wave
 * @property CarbonImmutable|null $phase_2_notification_date
 * @property string|null $phase_2_notification_reference
 * @property bool $voluntary_phase_2_enabled
 * @property CarbonImmutable|null $voluntary_phase_2_effective_date
 * @property ZatcaEvidenceType $phase_verification_source
 * @property CarbonImmutable|null $evidence_effective_date
 * @property string|null $verification_notes
 * @property string|null $change_reason
 * @property bool $is_backdated
 * @property bool $is_downgrade
 * @property ZatcaRegulatoryRecordStatus $status
 * @property string $submitted_via
 * @property int|null $submitted_by
 * @property CarbonImmutable $submitted_at
 * @property int|null $verified_by
 * @property CarbonImmutable|null $verified_at
 * @property int|null $rejected_by
 * @property CarbonImmutable|null $rejected_at
 * @property string|null $rejection_reason
 * @property int|null $superseded_by_id
 * @property CarbonImmutable|null $superseded_at
 * @property bool $single_person_exception
 * @property string|null $exception_reason
 * @property string|null $step_up_method
 * @property CarbonImmutable|null $exception_notified_at
 * @property string|null $exception_notification_status
 */
class ZatcaRegulatoryPhaseRecord extends Model
{
    public const VIA_TENANT = 'tenant';

    public const VIA_PLATFORM = 'platform';

    private const REVIEW_COLUMNS = [
        'status', 'verified_by', 'verified_at', 'rejected_by', 'rejected_at', 'rejection_reason',
        'superseded_by_id', 'superseded_at', 'single_person_exception', 'exception_reason',
        'step_up_method', 'exception_notified_at', 'exception_notification_status', 'updated_at',
    ];

    private const TRANSITIONS = [
        'pending' => ['verified', 'rejected'],
        'verified' => ['superseded'],
    ];

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $record): void {
            $changed = array_keys($record->getDirty());
            $content = array_diff($changed, self::REVIEW_COLUMNS);

            if ($content !== []) {
                throw new LogicException('A regulatory phase record cannot be edited; submit a correction instead.');
            }

            if ($record->isDirty('status')) {
                $from = $record->getRawOriginal('status');
                $to = $record->status->value;

                if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                    throw new LogicException("A regulatory phase record cannot move from {$from} to {$to}.");
                }
            } elseif (array_diff($changed, ['exception_notified_at', 'exception_notification_status', 'updated_at']) !== []) {
                throw new LogicException('Review fields only change together with the record status.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Regulatory phase records are retained and cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'regulatory_phase' => ZatcaRegulatoryPhase::class,
            'phase_2_enforcement_date' => 'immutable_date',
            'phase_2_notification_date' => 'immutable_date',
            'voluntary_phase_2_enabled' => 'boolean',
            'voluntary_phase_2_effective_date' => 'immutable_date',
            'phase_verification_source' => ZatcaEvidenceType::class,
            'evidence_effective_date' => 'immutable_date',
            'is_backdated' => 'boolean',
            'is_downgrade' => 'boolean',
            'status' => ZatcaRegulatoryRecordStatus::class,
            'submitted_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'superseded_at' => 'immutable_datetime',
            'single_person_exception' => 'boolean',
            'exception_notified_at' => 'immutable_datetime',
        ];
    }

    public function isHighImpact(): bool
    {
        return $this->is_backdated || $this->is_downgrade;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<ZatcaRegulatoryEvidenceFile, $this>
     */
    public function evidence(): HasMany
    {
        return $this->hasMany(ZatcaRegulatoryEvidenceFile::class, 'phase_record_id');
    }
}
