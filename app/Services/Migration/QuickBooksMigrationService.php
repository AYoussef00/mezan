<?php

namespace App\Services\Migration;

use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Services\Migration\Importers\FixedAssetsImporter;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use App\Services\Migration\Importers\InventoryOpeningBalanceImporter;
use App\Services\Migration\Importers\OpenBillsImporter;
use App\Services\Migration\Importers\OpenInvoicesImporter;
use App\Services\Migration\Importers\TrialBalanceImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class QuickBooksMigrationService
{
    public const FINANCIAL_STEPS = [
        'general_ledger' => GeneralLedgerReplayImporter::class,
        'open_invoices' => OpenInvoicesImporter::class,
        'open_bills' => OpenBillsImporter::class,
        'inventory_opening_balance' => InventoryOpeningBalanceImporter::class,
        'fixed_assets' => FixedAssetsImporter::class,
        'trial_balance' => TrialBalanceImporter::class,
    ];

    private ?DataMigrationRun $posting = null;

    public function __construct(private readonly QuickBooksStaging $staging) {}

    public function startOrResume(Company $company, ?CarbonImmutable $conversionDate = null, ?DataMigrationMode $mode = null): DataMigrationRun
    {
        if (app()->bound('current_company') && ! app('current_company')->is($company)) {
            throw new RuntimeException('Company does not match the current workspace.');
        }

        return DB::transaction(function () use ($company, $conversionDate, $mode) {
            $company = Company::query()->lockForUpdate()->findOrFail($company->id);
            $run = DataMigrationRun::withoutGlobalScopes()->where('company_id', $company->id)->lockForUpdate()->first();

            // Unversioned runs may have posted batches even if a worker died
            // before recording progress. Never infer safety from a zero count.
            if ($run && ! $run->editable() && ($run->status !== DataMigrationStatus::Abandoned || $run->generation() === null)) {
                return $run;
            }
            if ($run?->editable()) {
                if ($mode && $mode !== $run->modeEnum() && ! array_diff(array_keys($run->step_results), ['setup', '_generation'])) {
                    $run->forceFill(['mode' => $mode, 'current_step' => 1, 'step_results' => ['_generation' => (string) Str::uuid()]])->save();
                }

                return $run;
            }

            $run ??= new DataMigrationRun(['company_id' => $company->id]);
            $run->forceFill([
                'status' => DataMigrationStatus::InProgress,
                'mode' => $mode ?? DataMigrationMode::OpeningBalance,
                'conversion_date' => $conversionDate ?? $this->defaultConversionDate($company),
                'history_start_date' => null,
                'current_step' => 1,
                'step_results' => ['_generation' => (string) Str::uuid()],
                'started_at' => now(),
                'completed_at' => null,
                'open_invoices_use_original_date' => true,
                'open_bills_use_original_date' => true,
                'auto_create_accounts' => false,
                'link_contact_names' => true,
                'reconstruct_documents' => false,
            ])->save();

            return $run->refresh();
        });
    }

    public function advance(DataMigrationRun $run): DataMigrationRun
    {
        return $this->jumpTo($run, $run->current_step + 1);
    }

    public function jumpTo(DataMigrationRun $run, int $step): DataMigrationRun
    {
        return DB::transaction(function () use ($run, $step) {
            $current = $run->lockedForImport();
            $current->forceFill(['current_step' => max(1, min($step, $current->lastStep()))])->save();

            return $current;
        });
    }

    public function reserveLedger(DataMigrationRun $run, int $files): string
    {
        $jobId = (string) Str::uuid();
        DB::transaction(function () use ($run, $files, $jobId) {
            $current = $run->lockedForImport();
            if ($current->modeEnum() !== DataMigrationMode::FullHistory) {
                throw new RuntimeException('A ledger upload requires full-history mode.');
            }
            $this->replace($current, 'general_ledger', [
                'status' => 'running', 'job' => $jobId, 'progress' => 0, 'files' => $files,
            ]);
        });

        return $jobId;
    }

    public function skip(DataMigrationRun $run, string $key): void
    {
        DB::transaction(function () use ($run, $key) {
            $current = $run->lockedForImport();
            if ($current->stepKey() !== $key || $key === 'review') {
                throw new RuntimeException('This import step has changed. Reload the wizard.');
            }
            $this->replace($current, $key, ['skipped' => true, 'committed_at' => now()->toIso8601String()]);
        });
    }

    private function replace(DataMigrationRun $run, string $key, array $payload): void
    {
        $results = $run->step_results;
        if (isset($results[$key]['source'])) {
            $this->staging->discardAfterCommit($run, $results[$key]['source']);
        }
        $results[$key] = $payload;
        $run->forceFill(['step_results' => $results])->save();
    }

    /** Validate the complete, immutable copy before publishing its manifest. */
    public function stage(string $key, array $paths, ImportContext $ctx, ?callable $progress = null): ImportResult
    {
        $run = $ctx->run;
        if (! $run->exists || ! $run->editable() || (int) $run->company_id !== (int) $ctx->company->id
            || ! isset(self::FINANCIAL_STEPS[$key]) || ! in_array($key, $run->steps(), true) || ! $paths) {
            throw new RuntimeException('Invalid import run, company or step.');
        }

        $source = $this->staging->store($ctx, $paths);
        try {
            try {
                $result = $this->staging->withFiles($run, $source, function ($local, $listing) use ($ctx, $key, $progress) {
                    $preview = clone $ctx;
                    $preview->accountTypesPath = $listing;
                    $importer = app(self::FINANCIAL_STEPS[$key]);

                    return $key === 'general_ledger'
                        ? $importer->validateFiles($local, $preview, $progress)
                        : $importer->preview($local[0], $preview);
                });
            } catch (\Exception $e) {
                // Malformed headers and dates can throw instead of returning
                // diagnostics. Do not leave an earlier upload ready to post.
                $result = new ImportResult(true, [], [['row' => 0, 'message' => $e->getMessage()]]);
            }
            $summary = $result->summary;
            $pending = $summary['validated'] ?? $summary['accepted'] ?? $summary['rows'] ?? 0;
            $payload = $result->hasErrors()
                ? ['status' => 'failed', 'errors' => array_slice($result->errors, 0, 100)]
                : array_merge($summary, [
                    'status' => 'staged', 'source' => $source, 'pending' => $pending,
                    'committed' => 0, 'staged_at' => now()->toIso8601String(),
                ]);

            DB::transaction(function () use ($run, $ctx, $key, $payload) {
                $current = $run->lockedForImport();
                $previous = $current->step_results[$key] ?? [];
                if (($previous['job'] ?? null) !== $ctx->jobId
                    || ($ctx->jobId !== null && ($previous['status'] ?? null) !== 'running')
                    || ($ctx->jobId === null && $previous !== ($run->step_results[$key] ?? []))
                    || ! $current->conversion_date->isSameDay($ctx->conversionDate)) {
                    throw new RuntimeException('Import settings or upload changed. Upload again.');
                }
                $this->replace($current, $key, $payload);
            });
        } catch (Throwable $e) {
            $this->staging->discard($run, $source);
            throw $e;
        }

        if ($result->hasErrors()) {
            $this->staging->discard($run, $source);
        }
        $run->refresh();
        unset($payload['source']);

        return new ImportResult(true, $result->previewRows, $result->errors, summary: $payload);
    }

    public function isFinalizing(DataMigrationRun $run): bool
    {
        return $this->posting === $run && DB::transactionLevel() > 0;
    }

    public function finalize(DataMigrationRun $run, bool $lockBooks = false): DataMigrationRun
    {
        return DB::transaction(function () use ($run, $lockBooks) {
            $company = Company::query()->lockForUpdate()->findOrFail($run->company_id);
            $current = $run->lockedForImport();
            $results = $current->step_results;
            if ($current->reviewFingerprint() !== $run->reviewFingerprint()) {
                throw new RuntimeException('The import changed. Review the current totals before finalizing.');
            }

            foreach (array_intersect_key($results, self::FINANCIAL_STEPS) as $key => $step) {
                if (! empty($step['skipped'])) {
                    continue;
                }
                if (($step['status'] ?? null) !== 'staged' || ! isset($step['source']) || ! in_array($key, $current->steps(), true)) {
                    throw new RuntimeException("Cannot finalize: {$key} is not validated. Finish or skip it first.");
                }
            }

            $this->posting = $current;
            try {
                foreach ($current->steps() as $key) {
                    if (! isset(self::FINANCIAL_STEPS[$key], $results[$key]['source'])) {
                        continue;
                    }
                    $source = $results[$key]['source'];
                    $result = $this->staging->withFiles($current, $source, function ($files, $listing) use ($company, $current, $key, $source) {
                        $ctx = new ImportContext(
                            company: $company, run: $current, conversionDate: CarbonImmutable::parse($current->conversion_date),
                            useOriginalDates: $source['original_dates'], sourceFormat: $source['format'],
                            autoCreateAccounts: $source['auto_create'], linkContactNames: $source['link_names'],
                            reconstructDocuments: $source['reconstruct'], accountTypesPath: $listing, finalizer: $this,
                        );

                        return app(self::FINANCIAL_STEPS[$key])->commit($key === 'general_ledger' ? $files : $files[0], $ctx);
                    });
                    if ($result->hasErrors() || $result->isDryRun) {
                        throw new RuntimeException("Could not post {$key}: ".($result->errors[0]['message'] ?? 'Not committed.'));
                    }
                    $results[$key] = $result->summary + [
                        'committed' => $results[$key]['pending'], 'pending' => 0, 'status' => 'done',
                        'committed_at' => now()->toIso8601String(),
                    ];
                    $this->staging->discardAfterCommit($current, $source);
                }
            } finally {
                $this->posting = null;
            }

            $lock = $current->modeEnum() === DataMigrationMode::OpeningBalance
                ? $current->conversion_date : ($lockBooks ? $current->history_start_date : null);
            if ($lock && (! $company->lock_date || $lock->gt($company->lock_date))) {
                $company->forceFill(['lock_date' => $lock])->save();
            }
            $current->forceFill(['step_results' => $results, 'status' => DataMigrationStatus::Completed, 'completed_at' => now()])->save();

            return $current;
        });
    }

    public function abandon(DataMigrationRun $run): DataMigrationRun
    {
        return DB::transaction(function () use ($run) {
            $current = $run->lockedForImport();
            $results = $current->step_results;
            foreach (array_intersect_key($results, self::FINANCIAL_STEPS) as $key => $step) {
                if ((isset($step['committed_at']) && empty($step['skipped'])) || ! empty($step['committed'])) {
                    throw new RuntimeException('Posted imports cannot be abandoned.');
                }
                if (isset($step['source'])) {
                    $this->staging->discardAfterCommit($current, $step['source']);
                }
                unset($results[$key]);
            }
            $current->forceFill(['status' => DataMigrationStatus::Abandoned, 'step_results' => $results, 'completed_at' => now()])->save();

            return $current;
        });
    }

    public function rollbackFullHistory(DataMigrationRun $run): never
    {
        throw new RuntimeException('Posted imports cannot be rolled back. Only pending staging can be abandoned.');
    }

    private function defaultConversionDate(Company $company): CarbonImmutable
    {
        $today = $company->currentDateTime();
        $month = (int) ($company->fiscal_year_start_month ?? 1);
        $candidate = CarbonImmutable::create($today->year, $month === 1 ? 12 : $month - 1, 1)->endOfMonth();

        return $candidate->greaterThan($today) ? $candidate->subYear()->endOfMonth() : $candidate;
    }
}
