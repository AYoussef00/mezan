<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaSubmissionStatus;
use App\Models\CreditMemo;
use App\Models\Invoice;

/**
 * Documents that still depend on the current ZATCA device: anything on its
 * way to ZATCA, and anything signed on the device that waits for a person.
 * Callers hold the company row lock and the device's chain rows.
 */
final class ZatcaOutstandingDocuments
{
    public const IN_FLIGHT = 'in_flight';

    public const NEEDS_ATTENTION = 'needs_attention';

    /**
     * @param  list<int>  $chainIds  the current device's chains
     * @return self::IN_FLIGHT|self::NEEDS_ATTENTION|null
     */
    public static function problem(int $companyId, array $chainIds): ?string
    {
        $inFlight = array_map(fn (ZatcaSubmissionStatus $status) => $status->value, [
            ZatcaSubmissionStatus::Pending,
            ZatcaSubmissionStatus::Queued,
            ZatcaSubmissionStatus::Processing,
            ZatcaSubmissionStatus::Submitted,
            ZatcaSubmissionStatus::Failed,
            ZatcaSubmissionStatus::SubmissionUnknown,
        ]);

        foreach ([Invoice::class, CreditMemo::class] as $model) {
            if ($model::query()->withoutGlobalScopes()->where('company_id', $companyId)->whereIn('zatca_status', $inFlight)->exists()) {
                return self::IN_FLIGHT;
            }

            if ($chainIds !== [] && $model::query()->withoutGlobalScopes()->where('company_id', $companyId)
                ->where('zatca_status', ZatcaSubmissionStatus::RequiresManualIntervention->value)
                ->whereIn('zatca_chain_id', $chainIds)->exists()) {
                return self::NEEDS_ATTENTION;
            }
        }

        return null;
    }
}
