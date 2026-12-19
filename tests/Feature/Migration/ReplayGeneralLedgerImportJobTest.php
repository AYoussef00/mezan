<?php

use App\Enums\AccountSubtype;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Models\Account;
use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use App\Services\Migration\QuickBooksMigrationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $this->company->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::create(2026, 7, 31),
        'current_step' => 5,
        'step_results' => [],
        'started_at' => now(),
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('validates in the worker and deletes transient uploads without posting until finalization', function () {
    Storage::fake('local');

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,,{$bank->name},750.00,\n"
        .",,,,,,{$income->name},,750.00\n";

    Storage::disk('local')->put('migrations/gl.csv', $csv);

    (new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id,
        runId: (int) $this->run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: false,
        linkContactNames: true,
        jobId: app(QuickBooksMigrationService::class)->reserveLedger($this->run, 1),
    ))->handle(app(GeneralLedgerReplayImporter::class));

    $run = $this->run->fresh();
    expect($run->isStepComplete('general_ledger'))->toBeTrue()
        ->and($run->step_results['general_ledger']['pending'])->toBe(1)
        ->and($run->step_results['general_ledger']['committed'])->toBe(0)
        ->and((int) $bank->fresh()->balance_cents)->toBe(0);

    Storage::disk('local')->assertMissing('migrations/gl.csv');
    $finalized = app(QuickBooksMigrationService::class)->finalize($run);
    expect($finalized->step_results['general_ledger']['committed'])->toBe(1);

    $bank->recomputeBalance();
    expect((int) $bank->balance_cents)->toBe(75000);
});

it('reads source files staged on object storage and deletes them there', function () {
    // The web request that took the upload and the worker running this job
    // share no filesystem on a multi-container host; only the bucket.
    Storage::fake('local');
    Storage::fake('s3');
    config(['filesystems.roles.backups' => 's3']);

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,,{$bank->name},750.00,\n"
        .",,,,,,{$income->name},,750.00\n";

    Storage::disk('s3')->put('migrations/gl.csv', $csv);

    (new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id,
        runId: (int) $this->run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: false,
        linkContactNames: true,
        disk: 's3',
        jobId: app(QuickBooksMigrationService::class)->reserveLedger($this->run, 1),
    ))->handle(app(GeneralLedgerReplayImporter::class));

    expect($this->run->fresh()->step_results['general_ledger']['pending'])->toBe(1);

    Storage::disk('s3')->assertMissing('migrations/gl.csv');
    $finalized = app(QuickBooksMigrationService::class)->finalize($this->run->fresh());
    expect($finalized->step_results['general_ledger']['committed'])->toBe(1)
        ->and((int) $bank->fresh()->balance_cents)->toBe(75000);
});

it('rejects a stale queued upload after abandon and reuse of the company run row', function () {
    Storage::fake('local');
    $service = app(QuickBooksMigrationService::class);
    $job = new ReplayGeneralLedgerImport(
        $this->company->id, $this->run->id, ['migrations/stale.csv'], 'csv', false, true,
        jobId: $service->reserveLedger($this->run, 1),
    );
    $service->abandon($this->run);
    $new = $service->startOrResume($this->company, mode: DataMigrationMode::FullHistory);
    $job->handle(app(GeneralLedgerReplayImporter::class));
    expect($new->fresh()->step_results)->toBe($new->step_results);
});

it('blocks finalization during validation and when any file contains errors', function () {
    Storage::fake('local');
    $service = app(QuickBooksMigrationService::class);
    $jobId = $service->reserveLedger($this->run, 2);
    expect(fn () => $service->finalize($this->run->fresh()))->toThrow(RuntimeException::class);
    $header = "trans_no,type,date,num,name,memo,account,debit,credit\n";
    Storage::disk('local')->put('migrations/a.csv', $header."1,JE,2024-01-01,,,,Brand new account,1.00,\n,,,,,,Offset,,1.00\n");
    Storage::disk('local')->put('migrations/b.csv', $header."2,JE,2024-01-02,,,,Brand new account,1.00,\n,,,,,,Offset,,2.00\n");
    (new ReplayGeneralLedgerImport(
        $this->company->id, $this->run->id, ['migrations/a.csv', 'migrations/b.csv'], 'csv', true, true, jobId: $jobId,
    ))->handle(app(GeneralLedgerReplayImporter::class));
    $failed = $this->run->fresh();
    expect($failed->isStepComplete('general_ledger'))->toBeFalse()
        ->and($failed->step_results['general_ledger']['status'])->toBe('failed')
        ->and($failed->step_results['general_ledger']['errors'][0]['message'])->toContain('does not balance')
        ->and(fn () => $service->finalize($failed))->toThrow(RuntimeException::class)
        ->and(Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Brand new account')->exists())->toBeFalse();
});
