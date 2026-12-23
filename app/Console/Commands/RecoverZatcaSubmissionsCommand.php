<?php

namespace App\Console\Commands;

use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Jobs\Zatca\SubmitZatcaCreditMemoJob;
use App\Jobs\Zatca\SubmitZatcaInvoiceJob;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Services\Zatca\ZatcaAuditTrail;
use App\Services\Zatca\ZatcaCompanySettings;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Sweeps ZATCA documents a dead worker or lost job left behind and queues
 * them again. Every step is a conditional update, so overlapping or repeated
 * runs change nothing twice. The ICV/PIH chain is never touched: a document
 * that was already signed into it is resent with its stored XML.
 *
 * --resubmit lets a person send one document that needs manual intervention
 * back through the queue (never a ZATCA rejection).
 */
class RecoverZatcaSubmissionsCommand extends Command
{
    protected $signature = 'zatca:recover
        {--resubmit : Requeue the single document given by --invoice or --credit-memo}
        {--invoice= : Invoice id for --resubmit}
        {--credit-memo= : Credit memo id for --resubmit}';

    protected $description = 'Recover ZATCA submissions left by crashed workers or lost jobs.';

    public function handle(ZatcaAuditTrail $audit): int
    {
        if ($this->option('resubmit')) {
            return $this->resubmit($audit);
        }

        $counts = ['expired' => 0, 'requeued' => 0];
        foreach ([Invoice::class, CreditMemo::class] as $model) {
            $counts['expired'] += $this->expireLeases($model, $audit);
            $counts['requeued'] += $this->requeueStale($model, $audit);
        }

        $this->info("Recovered {$counts['expired']} abandoned and requeued {$counts['requeued']} stalled ZATCA submission(s).");

        return self::SUCCESS;
    }

    /**
     * A worker that died before chaining leaves nothing behind, so the
     * document starts over. One that died after chaining may have reached
     * ZATCA, so its outcome is unknown and it is resent as-is.
     *
     * @param  class-string<Invoice|CreditMemo>  $model
     */
    private function expireLeases(string $model, ZatcaAuditTrail $audit): int
    {
        $recovered = 0;
        $expired = $model::query()->withoutGlobalScopes()
            ->whereIn('zatca_status', [ZatcaSubmissionStatus::Processing->value, ZatcaSubmissionStatus::Submitted->value])
            ->where('zatca_lease_until', '<=', now())
            ->pluck('id');

        foreach ($expired as $id) {
            $document = $model::query()->withoutGlobalScopes()->find($id);
            if ($document === null) {
                continue;
            }

            $from = $document->zatca_status;
            $to = $document->zatca_chain_id === null ? ZatcaSubmissionStatus::Pending : ZatcaSubmissionStatus::SubmissionUnknown;

            $updated = $model::query()->withoutGlobalScopes()
                ->whereKey($id)
                ->where('zatca_status', $from?->value)
                ->where('zatca_lease_until', '<=', now())
                ->update(['zatca_status' => $to->value, 'zatca_lease_until' => null, 'updated_at' => now()]);

            if ($updated === 1) {
                $audit->record($document->refresh(), 'recovered_abandoned_lease', $from, $to);
                $this->dispatchFor($document);
                $recovered++;
            }
        }

        return $recovered;
    }

    /**
     * @param  class-string<Invoice|CreditMemo>  $model
     */
    private function requeueStale(string $model, ZatcaAuditTrail $audit): int
    {
        $queuedBefore = now()->subMinutes(max(1, (int) config('zatca.submission.stale_queued_minutes', 10)));
        $retryBefore = now()->subMinutes(max(1, (int) config('zatca.submission.stale_retry_minutes', 180)));

        $stale = $model::query()->withoutGlobalScopes()
            ->whereNull('zatca_lease_until')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q
                    ->whereIn('zatca_status', [ZatcaSubmissionStatus::Queued->value, ZatcaSubmissionStatus::Pending->value])
                    ->where('updated_at', '<=', $queuedBefore))
                ->orWhere(fn ($q) => $q
                    ->whereIn('zatca_status', [ZatcaSubmissionStatus::Failed->value, ZatcaSubmissionStatus::SubmissionUnknown->value])
                    ->where('updated_at', '<=', $retryBefore)))
            ->get();

        foreach ($stale as $document) {
            $audit->record($document, 'requeued_stalled', $document->zatca_status, $document->zatca_status);
            $this->dispatchFor($document);
        }

        return $stale->count();
    }

    private function resubmit(ZatcaAuditTrail $audit): int
    {
        $document = match (true) {
            filled($this->option('invoice')) => Invoice::query()->withoutGlobalScopes()->find((int) $this->option('invoice')),
            filled($this->option('credit-memo')) => CreditMemo::query()->withoutGlobalScopes()->find((int) $this->option('credit-memo')),
            default => null,
        };

        if ($document === null) {
            $this->error('Pass --invoice=ID or --credit-memo=ID of an existing document.');

            return self::FAILURE;
        }

        if ($document->zatca_status !== ZatcaSubmissionStatus::RequiresManualIntervention) {
            $this->error('Only documents that need manual intervention can be resubmitted. ZATCA rejections need a new document.');

            return self::FAILURE;
        }

        if ($document->zatca_error_class === ZatcaErrorClass::RestoredCopy) {
            $this->error('This document was copied by a backup restore. It belongs to the original organization\'s ZATCA device and must be reconciled there; it can never be submitted from this copy.');

            return self::FAILURE;
        }

        if ($document->zatca_error_class === ZatcaErrorClass::RestoredCompanyRequiresOnboarding
            && ZatcaCompanySettings::for($document->company)->requiresFreshOnboarding()) {
            $this->error('This restored organization has not completed its own ZATCA onboarding yet. Onboard a new device first.');

            return self::FAILURE;
        }

        $to = $document->zatca_chain_id === null ? ZatcaSubmissionStatus::Pending : ZatcaSubmissionStatus::Failed;
        $updated = $document->newQueryWithoutScopes()
            ->whereKey($document->getKey())
            ->where('zatca_status', ZatcaSubmissionStatus::RequiresManualIntervention->value)
            ->where(fn ($query) => $query->whereNull('zatca_error_class')
                ->orWhere('zatca_error_class', '!=', ZatcaErrorClass::RestoredCopy->value))
            ->update([
                'zatca_status' => $to->value,
                'zatca_attempts' => 0,
                'zatca_error_class' => null,
                'zatca_lease_until' => null,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            $this->error('The document changed while resubmitting; nothing was done.');

            return self::FAILURE;
        }

        $audit->record($document->refresh(), 'manual_resubmit', ZatcaSubmissionStatus::RequiresManualIntervention, $to);
        $this->dispatchFor($document);
        $this->info('Queued for ZATCA.');

        return self::SUCCESS;
    }

    private function dispatchFor(Model $document): void
    {
        $document instanceof CreditMemo
            ? SubmitZatcaCreditMemoJob::dispatch((int) $document->getKey())
            : SubmitZatcaInvoiceJob::dispatch((int) $document->getKey());
    }
}
