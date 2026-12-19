<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Services\Migration\ImportContext;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use App\Services\Migration\ImportResult;
use App\Support\Storage\TemporaryLocalFile;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Validate every export in the background. The reviewed copies belong to
 * the run; only the transient queue uploads are removed by this job.
 */
class ReplayGeneralLedgerImport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    /**
     * Disk the source files were staged on. A plain property with a default
     * rather than a promoted one, so a job queued before the field existed
     * still unserializes — its files are on the local disk.
     */
    public string $disk = 'local';

    /**
     * @param  list<string>  $storedPaths
     * @param  ?string  $accountTypesPath  stored path to a QuickBooks Account Listing CSV used to type auto-created accounts (CSV replays only)
     */
    public function __construct(
        public int $companyId,
        public int $runId,
        public array $storedPaths,
        public string $sourceFormat,
        public bool $autoCreateAccounts,
        public bool $linkContactNames,
        public bool $reconstructDocuments = false,
        public ?string $accountTypesPath = null,
        ?string $disk = null,
        public ?string $jobId = null,
    ) {
        $this->disk = $disk ?? 'local';
    }

    public function handle(GeneralLedgerReplayImporter $importer): void
    {
        // Old serialized jobs have no reservation and must never resume posting.
        if (! isset($this->jobId)) {
            return;
        }

        $run = DataMigrationRun::withoutGlobalScopes()->where('company_id', $this->companyId)->findOrFail($this->runId);
        if (! $this->patchProgress($run, ['progress' => 0])) {
            $this->cleanup();

            return;
        }
        $company = Company::query()->findOrFail($this->companyId);

        // The Account Listing, when given, rides along as the last path.
        $sources = $this->accountTypesPath !== null
            ? [...$this->storedPaths, $this->accountTypesPath]
            : $this->storedPaths;

        try {
            TemporaryLocalFile::withAll($this->disk, $sources, function (array $localPaths) use ($importer, $company, $run): ImportResult {
                $accountTypesPath = $this->accountTypesPath !== null ? array_pop($localPaths) : null;

                $ctx = new ImportContext(
                    company: $company,
                    run: $run,
                    conversionDate: CarbonImmutable::parse($run->conversion_date),
                    sourceFormat: $this->sourceFormat,
                    autoCreateAccounts: $this->autoCreateAccounts,
                    linkContactNames: $this->linkContactNames,
                    reconstructDocuments: $this->reconstructDocuments,
                    accountTypesPath: $accountTypesPath,
                    jobId: $this->jobId,
                );

                return $importer->commit(
                    $localPaths,
                    $ctx,
                    onProgress: fn (int $processed) => $this->patchProgress($run, ['status' => 'running', 'progress' => $processed]),
                );
            });
        } catch (Throwable $e) {
            if ($this->patchProgress($run, ['status' => 'failed', 'message' => $e->getMessage()])) {
                throw $e;
            }
        } finally {
            $this->cleanup();
        }
    }

    protected function cleanup(): void
    {
        foreach ($this->storedPaths as $path) {
            Storage::disk($this->disk)->delete($path);
        }

        if ($this->accountTypesPath !== null) {
            Storage::disk($this->disk)->delete($this->accountTypesPath);
        }
    }

    /**
     * Merge a patch into step_results['general_ledger'] without marking the step complete.
     *
     * @param  array<string, mixed>  $patch
     */
    protected function patchProgress(DataMigrationRun $run, array $patch): bool
    {
        return DB::transaction(function () use ($run, $patch) {
            $current = DataMigrationRun::withoutGlobalScopes()->where('company_id', $this->companyId)->lockForUpdate()->findOrFail($run->id);
            $results = $current->step_results;
            $step = $results['general_ledger'] ?? [];
            if (! $current->editable() || ($step['job'] ?? null) !== $this->jobId || $step['status'] !== 'running') {
                return false;
            }
            $results['general_ledger'] = array_merge($step, $patch);
            $current->forceFill(['step_results' => $results])->save();

            return true;
        });
    }
}
