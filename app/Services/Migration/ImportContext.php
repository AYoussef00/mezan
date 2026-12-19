<?php

namespace App\Services\Migration;

use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Models\OpeningBalanceState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Per-step inputs supplied by the migration wizard.
 * Importers should pull all environmental state from this rather than
 * reaching into the request or session.
 */
final class ImportContext
{
    public function __construct(
        public Company $company,
        public DataMigrationRun $run,
        public CarbonImmutable $conversionDate,
        public bool $useOriginalDates = true,
        // Full-history (GL replay) inputs:
        public string $sourceFormat = 'csv',
        public bool $autoCreateAccounts = false,
        public bool $linkContactNames = true,
        public bool $reconstructDocuments = false,
        // Absolute path to a QuickBooks Account Listing CSV used to type accounts the
        // CSV replay auto-creates (CSV exports carry no per-account type). Optional.
        public ?string $accountTypesPath = null,
        public ?string $jobId = null,
        private readonly ?QuickBooksMigrationService $finalizer = null,
    ) {}

    public function isFinalizing(): bool
    {
        return $this->finalizer?->isFinalizing($this->run) === true;
    }

    /** The independent opening workspace owns its own transaction and lock. */
    public function isOpeningWorkspace(): bool
    {
        if ($this->run->exists || $this->run->company_id !== null || DB::transactionLevel() === 0) {
            return false;
        }

        $state = OpeningBalanceState::withoutGlobalScopes()->where('company_id', $this->company->id)->lockForUpdate()->first();

        return $state && $state->asOf()->isSameDay($this->conversionDate) && $state->readOnlyReason() === null;
    }
}
