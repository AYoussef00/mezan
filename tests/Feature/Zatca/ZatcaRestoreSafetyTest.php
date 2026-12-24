<?php

use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\CompanyRole;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaIntegrationStatus;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Models\Invoice;
use App\Models\User;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaChain;
use App\Services\Backup\CompanyExporter;
use App\Services\Restore\CompanyImporter;
use App\Services\Zatca\ZatcaChainLedger;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaDeliveryGate;
use App\Services\Zatca\ZatcaOnboarding;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| A restored company is a copy, not the original EGS unit. It carries no ZATCA
| credentials, never submits the original's in-flight documents, and issues
| nothing to ZATCA until it has onboarded a device of its own.
*/

function rsNewCertificateToken(): string
{
    $config = ['config' => zatcaTestOpensslConfig(), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $key = openssl_pkey_new($config);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'RESTORED-EGS'], $key, $config), null, $key, 30, $config);
    openssl_x509_export($cert, $pem);

    return base64_encode(preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem));
}

/**
 * @param  array<string, mixed>  $zatca
 */
function rsDoc(Company $company, string $number, string $status, array $zatca = []): Invoice
{
    $invoice = chainTestInvoice($company, $number);
    $invoice->forceFill([
        'zatca_status' => $status,
        'uuid' => (string) Str::uuid(),
        'zatca_icv' => $zatca['icv'] ?? null,
        'zatca_invoice_hash' => $zatca['hash'] ?? null,
        'zatca_qr' => $zatca['qr'] ?? null,
        'zatca_chain_id' => $zatca['chain_id'] ?? null,
        'zatca_error_class' => $zatca['error_class'] ?? null,
        'zatca_response' => $zatca['response'] ?? null,
        'zatca_attempts' => $zatca['attempts'] ?? 0,
        'zatca_lease_until' => $zatca['lease'] ?? null,
    ])->save();

    return $invoice->fresh();
}

function rsExport(Company $company, User $owner): string
{
    app()->instance('current_company', $company);
    $backup = CompanyBackup::create([
        'status' => CompanyBackupStatus::Pending,
        'requested_by_user_id' => $owner->id,
        'app_version' => config('version.app'),
        'schema_version' => config('version.schema'),
    ]);
    app(CompanyExporter::class)->export($backup);
    $backup->refresh();
    expect($backup->status)->toBe(CompanyBackupStatus::Ready);

    return Storage::disk('local')->path($backup->file_path);
}

function rsRestore(Company $company, User $owner): array
{
    $zipAbs = rsExport($company, $owner);
    $restorePath = 'restores/'.basename($zipAbs);
    Storage::disk('local')->put($restorePath, file_get_contents($zipAbs));

    $restore = CompanyRestore::create([
        'requested_by_user_id' => $owner->id,
        'status' => CompanyRestoreStatus::Pending,
        'file_path' => $restorePath,
        'file_size_bytes' => Storage::disk('local')->size($restorePath),
        'sha256' => hash_file('sha256', Storage::disk('local')->path($restorePath)),
    ]);

    app()->forgetInstance('current_company');
    app(CompanyImporter::class)->import($restore);
    $restore->refresh();
    expect($restore->status)->toBe(CompanyRestoreStatus::Completed);

    return [Company::findOrFail($restore->company_id), $zipAbs];
}

function rsCopyOf(Company $restored, string $number): Invoice
{
    return Invoice::withoutGlobalScopes()->where('company_id', $restored->id)->where('invoice_no', $number)->sole();
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::fake(config('zatca.xml_disk'));
    config(['zatca.enabled' => true]);

    $this->owner = User::factory()->create();
    $this->company = chainTestCompany();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    ZatcaCompanySettings::for($this->company)->merge([
        'compliance_csid' => base64_encode('original-compliance-csid'),
        'compliance_secret' => 'original-compliance-secret',
        'compliance_certificate' => chainTestKeys()['certificate'],
        'compliance_request_id' => '1111',
        'production_request_id' => '2222',
    ]);
    $this->company->refresh();

    $chain = app(ZatcaChainLedger::class)->active($this->company, ZatcaCompanySettings::for($this->company));
    $this->chainId = $chain->id;

    $this->docs = [
        'processing' => rsDoc($this->company, 'RS-PROC', 'processing', ['chain_id' => $chain->id, 'icv' => 1, 'hash' => 'hash-1', 'qr' => 'qr-1', 'attempts' => 1, 'lease' => now()->subMinute()]),
        'submitted' => rsDoc($this->company, 'RS-SUB', 'submitted', ['chain_id' => $chain->id, 'icv' => 2, 'hash' => 'hash-2', 'qr' => 'qr-2', 'attempts' => 1, 'lease' => now()->addMinute()]),
        'unknown' => rsDoc($this->company, 'RS-UNK', 'submission_unknown', ['chain_id' => $chain->id, 'icv' => 3, 'hash' => 'hash-3', 'qr' => 'qr-3', 'attempts' => 2, 'error_class' => 'network_unknown', 'response' => ['message' => 'timeout']]),
        'failed' => rsDoc($this->company, 'RS-FAIL', 'failed', ['chain_id' => $chain->id, 'icv' => 4, 'hash' => 'hash-4', 'qr' => 'qr-4', 'attempts' => 1, 'error_class' => 'server_error']),
        'pending' => rsDoc($this->company, 'RS-PEND', 'pending'),
        'manual' => rsDoc($this->company, 'RS-MAN', 'requires_manual_intervention', ['chain_id' => $chain->id, 'icv' => 5, 'hash' => 'hash-5', 'error_class' => 'device_changed']),
        'skipped' => rsDoc($this->company, 'RS-SKIP', 'skipped', ['response' => ['reason' => 'jurisdiction_or_disabled']]),
        'reported' => rsDoc($this->company, 'RS-REP', 'reported', ['chain_id' => $chain->id, 'icv' => 6, 'hash' => 'hash-6', 'qr' => 'qr-6']),
    ];

    $this->originalSettings = $this->company->fresh()->settings;
    $this->originalInvoices = Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('id')->get()
        ->map(fn (Invoice $i) => $i->getAttributes())->all();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('parks every in-flight restored document permanently, with its evidence', function () {
    [$restored] = rsRestore($this->company, $this->owner);

    foreach (['processing' => 'RS-PROC', 'submitted' => 'RS-SUB', 'unknown' => 'RS-UNK', 'failed' => 'RS-FAIL', 'pending' => 'RS-PEND', 'manual' => 'RS-MAN'] as $key => $number) {
        $original = $this->docs[$key];
        $copy = rsCopyOf($restored, $number);

        expect($copy->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
            ->and($copy->zatca_error_class)->toBe(ZatcaErrorClass::RestoredCopy)
            ->and($copy->zatca_chain_id)->toBeNull()
            ->and($copy->zatca_lease_until)->toBeNull()
            ->and($copy->uuid)->toBe($original->uuid)
            ->and($copy->zatca_icv)->toBe($original->zatca_icv)
            ->and($copy->zatca_invoice_hash)->toBe($original->zatca_invoice_hash)
            ->and($copy->zatca_qr)->toBe($original->zatca_qr)
            ->and($copy->zatca_response['restored_copy']['original_document_id'])->toBe($original->id)
            ->and($copy->zatca_response['restored_copy']['original_status'])->toBe($original->zatca_status->value)
            ->and($copy->zatca_response['restored_copy']['original_chain_id'])->toBe($original->zatca_chain_id)
            ->and($copy->zatca_response['restored_copy']['original_error_class'])->toBe($original->zatca_error_class?->value);
    }

    expect(rsCopyOf($restored, 'RS-UNK')->zatca_response['restored_copy']['original_response'])->toBe(['message' => 'timeout'])
        ->and(rsCopyOf($restored, 'RS-SKIP')->zatca_status)->toBe(ZatcaSubmissionStatus::Skipped)
        ->and(rsCopyOf($restored, 'RS-SKIP')->zatca_error_class)->toBeNull()
        ->and(rsCopyOf($restored, 'RS-SKIP')->zatca_response)->toBe(['reason' => 'jurisdiction_or_disabled'])
        ->and(rsCopyOf($restored, 'RS-REP')->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and(rsCopyOf($restored, 'RS-REP')->zatca_error_class)->toBeNull();
});

it('never lets restored documents reach recovery, chaining, signing or HTTP', function () {
    Http::fake();
    [$restored] = rsRestore($this->company, $this->owner);

    // Even a copy pushed back into a retryable state is ignored.
    Invoice::withoutGlobalScopes()->whereKey(rsCopyOf($restored, 'RS-FAIL')->id)->update([
        'zatca_status' => 'failed', 'updated_at' => now()->subDay(),
    ]);
    Invoice::withoutGlobalScopes()->whereKey(rsCopyOf($restored, 'RS-PROC')->id)->update([
        'zatca_status' => 'processing', 'zatca_lease_until' => now()->subHour(),
    ]);

    $this->artisan('zatca:recover')->assertSuccessful();

    foreach (['RS-PROC', 'RS-SUB', 'RS-UNK', 'RS-FAIL', 'RS-PEND', 'RS-MAN'] as $number) {
        $copy = rsCopyOf($restored, $number);
        $before = $copy->getAttributes();
        $after = zatca()->processPostedInvoice($copy);

        expect($after->zatca_error_class)->toBe(ZatcaErrorClass::RestoredCopy)
            ->and($after->zatca_chain_id)->toBeNull()
            ->and($after->zatca_response)->toBe($copy->zatca_response)
            ->and($after->zatca_attempts)->toBe($before['zatca_attempts']);
    }

    Http::assertNothingSent();
    expect(ZatcaChain::query()->where('company_id', $restored->id)->count())->toBe(0)
        ->and(ZatcaArtifact::query()->where('company_id', $restored->id)->count())->toBe(0);
});

it('refuses --resubmit for a restored copy', function () {
    [$restored] = rsRestore($this->company, $this->owner);
    $copy = rsCopyOf($restored, 'RS-UNK');

    $this->artisan('zatca:recover', ['--resubmit' => true, '--invoice' => $copy->id])->assertFailed();

    expect($copy->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($copy->fresh()->zatca_error_class)->toBe(ZatcaErrorClass::RestoredCopy);
});

it('strips credentials and the EGS identity at export and at restore, without touching the original', function () {
    [$restored, $zipAbs] = rsRestore($this->company, $this->owner);

    $zip = new ZipArchive;
    expect($zip->open($zipAbs))->toBeTrue();
    $bundle = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $bundle .= (string) $zip->getFromIndex($i);
    }
    $zip->close();

    $original = $this->originalSettings['zatca'];
    $certBody = preg_replace('/-----[A-Z ]+-----|\s+/', '', $original['certificate']);
    foreach ([$original['private_key_encrypted'], $original['secret_encrypted'], $original['compliance_secret_encrypted'], $original['csid'], $original['compliance_csid'], 'EGS-1', 'test-secret', substr($certBody, 20, 60)] as $secret) {
        expect(str_contains($bundle, $secret))->toBeFalse();
        expect(str_contains(str_replace('\\/', '/', $bundle), $secret))->toBeFalse();
    }

    $zatca = ZatcaCompanySettings::for($restored)->all();
    expect(array_keys($zatca))->each->toBeIn(['enabled', 'environment', 'seller_name', 'crn', 'branch_name', 'business_category', 'invoice_types', ZatcaCompanySettings::RESTORE_MARKER])
        ->and($zatca['seller_name'])->toBe('MEZAN Saudi LLC')
        ->and($zatca[ZatcaCompanySettings::RESTORE_MARKER]['source_company_id'])->toBe($this->company->id)
        ->and($zatca[ZatcaCompanySettings::RESTORE_MARKER])->not->toHaveKey('onboarded')
        ->and($zatca[ZatcaCompanySettings::RESTORE_MARKER]['identity_fingerprints'])->toContain(...array_values(ZatcaCompanySettings::identityFingerprints($original)));

    $settings = ZatcaCompanySettings::for($restored);
    expect($settings->requiresFreshOnboarding())->toBeTrue()
        ->and($settings->hasProductionCredentials())->toBeFalse()
        ->and($settings->isReadyForReporting())->toBeFalse()
        ->and($settings->integrationStatus())->toBe(ZatcaIntegrationStatus::RequiresOnboarding)
        ->and(app(ZatcaOnboarding::class)->currentStep($restored))->not->toBe(ZatcaOnboarding::STEP_DONE);

    expect(fn () => app(ZatcaChainLedger::class)->active($restored, $settings))->toThrow(LogicException::class);

    // The original organization is untouched by export and restore.
    expect($this->company->fresh()->settings)->toBe($this->originalSettings)
        ->and(ZatcaCompanySettings::for($this->company->fresh())->requiresFreshOnboarding())->toBeFalse()
        ->and(ZatcaCompanySettings::for($this->company->fresh())->isReadyForReporting())->toBeTrue()
        ->and(Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('id')->get()->map(fn (Invoice $i) => $i->getAttributes())->all())
        ->toBe($this->originalInvoices)
        ->and(ZatcaChain::query()->whereKey($this->chainId)->exists())->toBeTrue();
});

it('blocks new tax invoices in a restored company before onboarding, and never delivers them as compliant', function () {
    Http::fake();
    [$restored] = rsRestore($this->company, $this->owner);

    $invoice = zatca()->processPostedInvoice(chainTestInvoice($restored, 'NEW-1'));

    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($invoice->zatca_error_class)->toBe(ZatcaErrorClass::RestoredCompanyRequiresOnboarding)
        ->and($invoice->zatca_qr)->toBeNull()
        ->and($invoice->zatca_chain_id)->toBeNull()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice))->toBeFalse()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered(rsCopyOf($restored, 'RS-PROC')))->toBeFalse();

    // Switching ZATCA off in the copy does not make its documents deliverable.
    ZatcaCompanySettings::for($restored)->merge(['enabled' => false]);
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();

    $this->artisan('zatca:recover', ['--resubmit' => true, '--invoice' => $invoice->id])->assertFailed();
    Http::assertNothingSent();
});

it('refuses the original EGS identity in a restored company, however it is entered', function () {
    [$restored] = rsRestore($this->company, $this->owner);
    $settings = ZatcaCompanySettings::for($restored);
    $original = $this->originalSettings['zatca'];
    $rewrapped = "-----BEGIN CERTIFICATE-----\n".chunk_split(preg_replace('/-----[A-Z ]+-----|\s+/', '', $original['certificate']), 76, "\r\n").'-----END CERTIFICATE-----';

    foreach ([
        ['csid' => $original['csid']],
        ['certificate' => $rewrapped],
        ['egs_serial' => 'EGS-1'],
        ['compliance_csid' => $original['compliance_csid']],
    ] as $state) {
        expect(fn () => $settings->merge($state))->toThrow(RuntimeException::class);
    }

    expect(fn () => $settings->merge([ZatcaCompanySettings::RESTORE_MARKER => null]))->toThrow(LogicException::class);

    // A different identity entered by hand still does not clear the restriction.
    $settings->merge([
        'csid' => rsNewCertificateToken(),
        'secret' => 'other-secret',
        'certificate' => ZatcaCompanySettings::certificatePemFromToken(rsNewCertificateToken()),
        'private_key' => chainTestKeys()['private_key'],
        'egs_serial' => 'EGS-OTHER',
        'manual_credentials' => true,
        'enabled' => true,
    ]);

    expect($settings->hasProductionCredentials())->toBeTrue()
        ->and($settings->requiresFreshOnboarding())->toBeTrue()
        ->and($settings->isReadyForReporting())->toBeFalse()
        ->and(app(ZatcaOnboarding::class)->currentStep($restored))->not->toBe(ZatcaOnboarding::STEP_DONE);
});

it('clears the restriction only after ZATCA issues a production CSID for a new device', function () {
    [$restored] = rsRestore($this->company, $this->owner);
    $onboarding = app(ZatcaOnboarding::class);
    $settings = ZatcaCompanySettings::for($restored);
    $token = rsNewCertificateToken();

    $settings->merge([
        'egs_serial' => 'EGS-RESTORED',
        'private_key' => chainTestKeys()['private_key'],
        'csr' => "-----BEGIN CERTIFICATE REQUEST-----\nRESTORED\n-----END CERTIFICATE REQUEST-----\n",
        'compliance_csid' => base64_encode('restored-compliance-csid'),
        'compliance_secret' => 'restored-compliance-secret',
        'compliance_request_id' => '3333',
    ]);

    Http::fake(['*/production/csids' => Http::response(['requestID' => 4444, 'binarySecurityToken' => $token, 'secret' => 'restored-production-secret'])]);

    // Compliance checks have not passed: activation is refused before any request.
    expect(fn () => $onboarding->issueProductionCsid($restored->fresh()))->toThrow(RuntimeException::class);
    Http::assertNothingSent();

    $settings->merge(['compliance_checks' => collect($onboarding->sampleKeys($restored->fresh()))
        ->mapWithKeys(fn ($key) => [$key => ['status' => 'passed']])->all()]);

    $onboarding->issueProductionCsid($restored->fresh());

    $settings = ZatcaCompanySettings::for($restored->fresh());
    expect($settings->requiresFreshOnboarding())->toBeFalse()
        ->and($settings->isReadyForReporting())->toBeTrue()
        ->and($settings->integrationStatus())->not->toBe(ZatcaIntegrationStatus::RequiresOnboarding)
        ->and(app(ZatcaChainLedger::class)->active($restored->fresh(), $settings)->device_key)->toBe('EGS-RESTORED');

    // Restored copies stay parked even after the copy has its own device.
    expect(zatca()->processPostedInvoice(rsCopyOf($restored, 'RS-PEND'))->zatca_error_class)->toBe(ZatcaErrorClass::RestoredCopy);

    // Its own Simulation-issued device can be reset, but not pointed at another environment.
    expect($settings->hasProtectedIdentity())->toBeFalse()
        ->and(fn () => $settings->merge(['environment' => 'production']))->toThrow(RuntimeException::class)
        ->and(ZatcaCompanySettings::for($restored->fresh())->requiresFreshOnboarding())->toBeFalse()
        ->and(ZatcaCompanySettings::for($restored->fresh())->environment()->value)->toBe('simulation');
});

it('leaves a company that was never restored unaffected', function () {
    $settings = ZatcaCompanySettings::for($this->company->fresh());

    expect($settings->isRestoredCopy())->toBeFalse()
        ->and($settings->requiresFreshOnboarding())->toBeFalse()
        ->and($settings->isReadyForReporting())->toBeTrue();
});

it('discloses the ZATCA exclusions on the backup page and in the restore preview', function () {
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);

    $this->get(route('settings.backup-and-export', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('data-test="backup-zatca-exclusions"', false)
        ->assertSeeText('ZATCA records are not included');

    $zipAbs = rsExport($this->company, $this->owner);
    app()->forgetInstance('current_company');

    Livewire::test('pages::companies.restore')
        ->set('upload', UploadedFile::fake()->createWithContent('backup.zip', file_get_contents($zipAbs)))
        ->call('inspect')
        ->assertSet('mode', 'preview')
        ->assertSee('data-test="restore-zatca-notice"', false)
        ->assertSee('data-test="restore-zatca-exclusions"', false)
        ->assertSee('zatca_chains')
        ->assertSee('zatca_regulatory_evidence_files')
        ->assertSeeText('ZATCA: the restored company must onboard again');
});
