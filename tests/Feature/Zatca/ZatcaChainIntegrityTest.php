<?php

use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Jobs\Zatca\SubmitZatcaInvoiceJob;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaChain;
use App\Models\ZatcaChainEntry;
use App\Models\ZatcaSubmissionLog;
use App\Services\Zatca\InvoiceHashCalculator;
use App\Services\Zatca\ZatcaArtifactIntegrityException;
use App\Services\Zatca\ZatcaChainLedger;
use App\Services\Zatca\ZatcaCompanySettings;
use App\Services\Zatca\ZatcaDocumentStore;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');
    $this->company = chainTestCompany();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1. Concurrent ICV reservation
it('takes ICV slots under a row lock and never hands the same ICV out twice', function () {
    $ledger = app(ZatcaChainLedger::class);
    $settings = ZatcaCompanySettings::for($this->company);
    $chain = $ledger->active($this->company, $settings);

    DB::enableQueryLog();
    DB::transaction(fn () => $ledger->lockNext($chain));
    $locking = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains(strtolower($sql), 'for update'));
    DB::disableQueryLog();
    expect($locking)->not->toBeEmpty();

    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    // Workers holding stale company/settings copies still draw distinct counters.
    $staleCompanies = [$this->company->fresh(), $this->company->fresh(), $this->company->fresh()];
    $icvs = [];
    foreach ($staleCompanies as $i => $stale) {
        $invoice = chainTestInvoice($stale, 'CC-'.$i);
        $icvs[] = zatca()->processPostedInvoice($invoice)->zatca_icv;
    }

    expect($icvs)->toBe([1, 2, 3])
        ->and(chainOf($this->company)->last_icv)->toBe(3);

    $first = ZatcaChainEntry::query()->where('icv', 1)->where('zatca_chain_id', chainOf($this->company)->id)->firstOrFail();
    expect(fn () => ZatcaChainEntry::query()->create([
        'zatca_chain_id' => $first->zatca_chain_id,
        'company_id' => $first->company_id,
        'icv' => 1,
        'documentable_type' => 'duplicate',
        'documentable_id' => 999999,
        'document_uuid' => (string) Str::uuid(),
        'invoice_hash' => $first->invoice_hash,
        'previous_invoice_hash' => $first->previous_invoice_hash,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('does not lose settings written by another request through a stale company copy', function () {
    $stale = $this->company->fresh();
    ZatcaCompanySettings::for($this->company->fresh())->merge(['branch_name' => 'Jeddah']);
    ZatcaCompanySettings::for($stale)->merge(['business_category' => 'Retail']);

    $saved = ZatcaCompanySettings::for($this->company->fresh());
    expect($saved->branchName())->toBe('Jeddah')
        ->and($saved->businessCategory())->toBe('Retail')
        ->and($saved->csid())->toBe(base64_encode('test-csid'));
});

// 2. Failed invoice followed by a new invoice
it('lets the next invoice through after a failed one without consuming or skipping a counter', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(['message' => 'down'], 503)
        ->push(reportedResponse(), 200)]);

    $first = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'F-1'));
    expect($first->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown)
        ->and($first->zatca_icv)->toBe(1);

    $second = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'F-2'));
    expect($second->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($second->zatca_icv)->toBe(2)
        ->and($second->zatca_previous_hash)->toBe(expectedPih($first->zatca_invoice_hash));
});

it('consumes no counter when signing fails, and the next invoice takes it', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    // A damaged stored key: written below the settings API, as corruption would be.
    $stored = $this->company->fresh()->getRawOriginal('settings');
    $damaged = json_decode($stored, true);
    $damaged['zatca']['private_key_encrypted'] = Crypt::encryptString("-----BEGIN EC PRIVATE KEY-----\nbroken\n-----END EC PRIVATE KEY-----\n");
    Company::query()->whereKey($this->company->id)->update(['settings' => json_encode($damaged)]);

    $broken = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'S-1'));
    expect($broken->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($broken->zatca_error_class)->toBe(ZatcaErrorClass::Signing)
        ->and($broken->zatca_chain_id)->toBeNull()
        ->and(chainOf($this->company)?->last_icv ?? 0)->toBe(0)
        ->and(ZatcaArtifact::query()->count())->toBe(0);

    Company::query()->whereKey($this->company->id)->update(['settings' => $stored]);

    $next = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'S-2'));
    expect($next->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($next->zatca_icv)->toBe(1)
        ->and($next->zatca_previous_hash)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);
});

// 3. Rejection and recovery
it('keeps a rejected invoice in the chain, never retries it, and continues with the next', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(rejectedResponse(), 400)
        ->push(reportedResponse(), 200)]);

    $rejected = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'R-1'));
    expect($rejected->zatca_status)->toBe(ZatcaSubmissionStatus::Rejected)
        ->and($rejected->zatca_error_class)->toBe(ZatcaErrorClass::Validation)
        ->and($rejected->zatca_icv)->toBe(1)
        ->and($rejected->zatca_lease_until)->toBeNull()
        ->and($rejected->zatca_response['errors'][0]['code'] ?? null)->toBe('BR-KSA-01');

    $next = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'R-2'));
    expect($next->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($next->zatca_icv)->toBe(2)
        ->and($next->zatca_previous_hash)->toBe(expectedPih($rejected->zatca_invoice_hash));

    $again = zatca()->processPostedInvoice($rejected->fresh());
    expect($again->zatca_status)->toBe(ZatcaSubmissionStatus::Rejected);
    Http::assertSentCount(2);

    $this->artisan('zatca:recover', ['--resubmit' => true, '--invoice' => $rejected->id])->assertFailed();
    expect($rejected->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Rejected);
});

// 4. Timeout with unknown outcome
it('treats a timeout as an unknown outcome and resends the identical document', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->pushFailedConnection('timed out')
        ->push(reportedResponse(), 200)]);

    $unknown = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'T-1'));
    expect($unknown->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown)
        ->and($unknown->zatca_error_class)->toBe(ZatcaErrorClass::NetworkUnknown)
        ->and($unknown->zatca_icv)->toBe(1)
        ->and(chainOf($this->company)->last_icv)->toBe(1)
        ->and(chainOf($this->company)->last_invoice_hash)->toBe(expectedPih($unknown->zatca_invoice_hash));

    $retried = zatca()->processPostedInvoice($unknown->fresh());
    expect($retried->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($retried->zatca_icv)->toBe(1)
        ->and(chainOf($this->company)->last_icv)->toBe(1)
        ->and(ZatcaChainEntry::query()->count())->toBe(1);

    $bodies = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data());
    expect($bodies->last()['invoiceHash'])->toBe($unknown->zatca_invoice_hash)
        ->and($bodies->last()['uuid'])->toBe($unknown->uuid);
});

// 5. Duplicate job
it('skips a duplicate execution while another worker holds the document', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $invoice = chainTestInvoice($this->company, 'D-1');
    $invoice->forceFill(['zatca_lease_until' => now()->addMinutes(5), 'zatca_status' => ZatcaSubmissionStatus::Processing])->save();

    $result = zatca()->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::Processing)
        ->and($result->zatca_icv)->toBeNull()
        ->and(chainOf($this->company)?->last_icv ?? 0)->toBe(0)
        ->and(ZatcaSubmissionLog::query()->where('documentable_id', $invoice->id)->where('operation', 'duplicate_execution_skipped')->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('submits a finished document only once however many times it is processed', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $invoice = chainTestInvoice($this->company, 'D-2');

    zatca()->processPostedInvoice($invoice);
    zatca()->processPostedInvoice($invoice->fresh());
    (new SubmitZatcaInvoiceJob($invoice->id))->handle(zatca());

    Http::assertSentCount(1);
    expect(chainOf($this->company)->last_icv)->toBe(1);
});

it('does not queue the same document twice', function () {
    Queue::fake();

    SubmitZatcaInvoiceJob::dispatch(4242);
    SubmitZatcaInvoiceJob::dispatch(4242);

    Queue::assertPushed(SubmitZatcaInvoiceJob::class, 1);
});

// 6. Worker crash
it('recovers a document whose worker died after it was signed into the chain', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->pushFailedConnection()
        ->push(reportedResponse(), 200)]);

    $invoice = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'W-1'));
    // Simulate the worker dying mid-flight on a later attempt.
    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::Submitted, 'zatca_lease_until' => now()->subMinute()])->save();

    Queue::fake();
    $this->artisan('zatca:recover')->assertSuccessful();
    $this->artisan('zatca:recover')->assertSuccessful();

    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown)
        ->and($invoice->fresh()->zatca_lease_until)->toBeNull();
    Queue::assertPushed(SubmitZatcaInvoiceJob::class, fn ($job) => $job->invoiceId === $invoice->id);
    expect(ZatcaSubmissionLog::query()->where('documentable_id', $invoice->id)->where('operation', 'recovered_abandoned_lease')->count())->toBe(1);

    $done = zatca()->processPostedInvoice($invoice->fresh());
    expect($done->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($done->zatca_icv)->toBe(1)
        ->and(chainOf($this->company)->last_icv)->toBe(1);
});

it('restarts a document whose worker died before it entered the chain', function () {
    $invoice = chainTestInvoice($this->company, 'W-2');
    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::Processing, 'zatca_lease_until' => now()->subMinute()])->save();

    Queue::fake();
    $this->artisan('zatca:recover')->assertSuccessful();

    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Pending)
        ->and($invoice->fresh()->zatca_chain_id)->toBeNull()
        ->and(chainOf($this->company)?->last_icv ?? 0)->toBe(0);
    Queue::assertPushed(SubmitZatcaInvoiceJob::class);
});

// 7. Retry after temporary failure
it('releases the job with backoff on a temporary failure and succeeds on the retry', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(['message' => 'slow down'], 429)
        ->push(reportedResponse(), 200)]);
    $invoice = chainTestInvoice($this->company, 'RT-1');

    $job = (new SubmitZatcaInvoiceJob($invoice->id))->withFakeQueueInteractions();
    $job->handle(zatca());
    $job->assertReleased(delay: 60);

    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Failed)
        ->and($invoice->fresh()->zatca_error_class)->toBe(ZatcaErrorClass::RateLimited);

    $retry = (new SubmitZatcaInvoiceJob($invoice->id))->withFakeQueueInteractions();
    $retry->handle(zatca());
    $retry->assertNotReleased();

    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($invoice->fresh()->zatca_icv)->toBe(1);
});

it('hands the document to a person once automatic attempts run out, without moving the chain', function () {
    config(['zatca.submission.max_attempts' => 2]);
    Http::fake(['*/invoices/reporting/single' => Http::response(['message' => 'down'], 503)]);
    $invoice = chainTestInvoice($this->company, 'RT-2');

    zatca()->processPostedInvoice($invoice);
    zatca()->processPostedInvoice($invoice->fresh());
    $exhausted = zatca()->processPostedInvoice($invoice->fresh());

    expect($exhausted->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($exhausted->zatca_error_class)->toBe(ZatcaErrorClass::RetriesExhausted)
        ->and($exhausted->zatca_icv)->toBe(1)
        ->and(chainOf($this->company)->last_icv)->toBe(1);
    Http::assertSentCount(2);

    (new SubmitZatcaInvoiceJob($invoice->id))->failed(new RuntimeException('gave up'));
    expect(chainOf($this->company)->last_icv)->toBe(1);

    Queue::fake();
    $this->artisan('zatca:recover', ['--resubmit' => true, '--invoice' => $invoice->id])->assertSuccessful();
    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Failed)
        ->and($invoice->fresh()->zatca_attempts)->toBe(0);
    Queue::assertPushed(SubmitZatcaInvoiceJob::class);
});

it('rethrows unexpected local errors instead of swallowing them', function () {
    $invoice = chainTestInvoice($this->company, 'RT-3');
    config(['zatca.xml_disk' => 'missing-disk']);

    expect(fn () => zatca()->processPostedInvoice($invoice))->toThrow(InvalidArgumentException::class);

    expect($invoice->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Failed)
        ->and($invoice->fresh()->zatca_error_class)->toBe(ZatcaErrorClass::LocalGeneration)
        ->and($invoice->fresh()->zatca_chain_id)->toBeNull()
        ->and(chainOf($this->company)?->last_icv ?? 0)->toBe(0);
});

// 8. Original XML cannot be modified
it('keeps the signed original and the cleared XML as separate, unmodifiable files', function () {
    Http::fake(['*/invoices/clearance/single' => zatcaClearanceAccepts()]);

    $invoice = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'X-1', '310175397400003'));
    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::Cleared);

    $signed = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->sole();
    $cleared = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->sole();
    $store = app(ZatcaDocumentStore::class);

    expect($signed->path)->not->toBe($cleared->path)
        ->and($store->readVerified($cleared))->toBe(zatcaStampAsCleared($store->readVerified($signed)))
        ->and(hash('sha256', $store->readVerified($signed)))->toBe($signed->sha256)
        ->and(app(InvoiceHashCalculator::class)->hash($store->readVerified($signed)))->toBe($invoice->zatca_invoice_hash)
        ->and($invoice->zatca_xml_path)->toBe($cleared->path)
        ->and($invoice->zatca_response)->not->toHaveKey('cleared_invoice')
        ->and($invoice->zatca_response)->not->toHaveKey('raw');

    expect(fn () => $signed->forceFill(['sha256' => str_repeat('0', 64)])->save())->toThrow(LogicException::class)
        ->and(fn () => $signed->delete())->toThrow(LogicException::class)
        ->and(fn () => ZatcaChainEntry::query()->firstOrFail()->delete())->toThrow(LogicException::class)
        ->and(fn () => ZatcaSubmissionLog::query()->firstOrFail()->update(['operation' => 'x']))->toThrow(LogicException::class);

    Storage::disk('local')->put($signed->path, '<tampered/>');
    expect(fn () => $store->readVerified($signed->fresh()))->toThrow(ZatcaArtifactIntegrityException::class);
});

it('refuses to resend a signed document whose stored file was altered', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(['message' => 'down'], 503)
        ->push(reportedResponse(), 200)]);

    $invoice = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'X-2'));
    $signed = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->sole();
    Storage::disk('local')->put($signed->path, '<tampered/>');

    $result = zatca()->processPostedInvoice($invoice->fresh());

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($result->zatca_error_class)->toBe(ZatcaErrorClass::ArtifactIntegrity);
    Http::assertSentCount(1);
});

// 9. Tenant isolation
it('keeps each company on its own chain, storage and audit trail', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $other = chainTestCompany('311111111111113', 'EGS-1');

    $a1 = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'A-1'));
    $b1 = zatca()->processPostedInvoice(chainTestInvoice($other, 'B-1'));
    $a2 = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'A-2'));

    expect([$a1->zatca_icv, $a2->zatca_icv, $b1->zatca_icv])->toBe([1, 2, 1])
        ->and($b1->zatca_previous_hash)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH)
        ->and(chainOf($this->company)->id)->not->toBe(chainOf($other)->id)
        ->and(chainOf($this->company)->last_icv)->toBe(2)
        ->and(chainOf($other)->last_icv)->toBe(1)
        ->and(ZatcaCompanySettings::for($other->fresh())->acceptedIcv())->toBe(1);

    foreach ([$this->company, $other] as $company) {
        $chainId = chainOf($company)->id;
        expect(ZatcaChainEntry::query()->where('zatca_chain_id', $chainId)->where('company_id', '!=', $company->id)->exists())->toBeFalse()
            ->and(ZatcaArtifact::query()->where('company_id', $company->id)->pluck('path')->every(fn ($p) => str_contains($p, '/'.$company->id.'/')))->toBeTrue()
            ->and(ZatcaSubmissionLog::query()->where('zatca_chain_id', $chainId)->where('company_id', '!=', $company->id)->exists())->toBeFalse();
    }

    $logs = ZatcaSubmissionLog::query()->get();
    expect($logs->pluck('response')->filter()->toJson())->not->toContain('test-secret')
        ->and($logs->pluck('message')->filter()->implode(' '))->not->toContain('test-secret');
});

// 10. PIH/ICV continuity
it('links every document to the hash of the one before it, rejected or not', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(reportedResponse(), 200)
        ->push(rejectedResponse(), 400)
        ->pushFailedConnection()
        ->push(reportedResponse(), 200)]);

    foreach (['P-1', 'P-2', 'P-3', 'P-4'] as $number) {
        zatca()->processPostedInvoice(chainTestInvoice($this->company, $number));
    }

    $entries = ZatcaChainEntry::query()->where('zatca_chain_id', chainOf($this->company)->id)->orderBy('icv')->get();
    expect($entries->pluck('icv')->all())->toBe([1, 2, 3, 4])
        ->and($entries[0]->previous_invoice_hash)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);

    $store = app(ZatcaDocumentStore::class);
    foreach ($entries as $i => $entry) {
        if ($i > 0) {
            expect($entry->previous_invoice_hash)->toBe(expectedPih($entries[$i - 1]->invoice_hash));
        }

        $invoice = Invoice::query()->withoutGlobalScopes()->findOrFail($entry->documentable_id);
        $xml = $store->readVerified($store->latest($invoice, ZatcaArtifact::KIND_SIGNED));
        expect($invoice->zatca_icv)->toBe($entry->icv)
            ->and($xml)->toContain($entry->previous_invoice_hash)
            ->and(app(InvoiceHashCalculator::class)->hash($xml))->toBe($entry->invoice_hash);
    }

    expect(chainOf($this->company)->last_invoice_hash)->toBe(expectedPih($entries[3]->invoice_hash));
});

it('starts a fresh chain for a new device and holds documents signed on the old one', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(['message' => 'down'], 503)
        ->push(reportedResponse(), 200)]);

    $old = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'N-1'));
    $oldChain = chainOf($this->company);

    // N-1's outcome is unknown, so the settings API refuses a new device;
    // the change arrives below it, as raw data would.
    expect(fn () => ZatcaCompanySettings::for($this->company->fresh())->merge(['egs_serial' => 'EGS-2']))
        ->toThrow(RuntimeException::class, 'still being submitted');
    $settings = json_decode((string) DB::table('companies')->where('id', $this->company->id)->value('settings'), true);
    $settings['zatca']['egs_serial'] = 'EGS-2';
    DB::table('companies')->where('id', $this->company->id)->update(['settings' => json_encode($settings)]);

    $stuck = zatca()->processPostedInvoice($old->fresh());
    expect($stuck->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($stuck->zatca_error_class)->toBe(ZatcaErrorClass::DeviceChanged);

    $new = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'N-2'));
    expect($new->zatca_icv)->toBe(1)
        ->and($new->zatca_chain_id)->not->toBe($oldChain->id)
        ->and($oldChain->fresh()->last_icv)->toBe(1);
});

it('carries a legacy settings chain and its held document over without resetting anything', function () {
    $invoice = chainTestInvoice($this->company, 'L-1');
    $legacyXml = '<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>L-1</ID></Invoice>';
    $legacyHash = app(InvoiceHashCalculator::class)->hash($legacyXml);
    Storage::disk('local')->put('zatca/xml/'.$this->company->id.'/invoice-'.$invoice->id.'.xml', $legacyXml);

    $invoice->forceFill([
        'uuid' => (string) Str::uuid(),
        'zatca_status' => ZatcaSubmissionStatus::Failed,
        'zatca_icv' => 8,
        'zatca_invoice_hash' => $legacyHash,
        'zatca_previous_hash' => 'previous-pih',
        'zatca_xml_path' => 'zatca/xml/'.$this->company->id.'/invoice-'.$invoice->id.'.xml',
    ])->save();

    ZatcaCompanySettings::for($this->company->fresh())->merge([
        'icv' => 7,
        'previous_invoice_hash' => 'previous-pih',
        'reserved_icv' => 8,
        'reserved_document' => 'invoice:'.$invoice->id,
    ]);
    ZatcaChain::query()->where('company_id', $this->company->id)->delete();

    $migration = require database_path('migrations/2026_12_22_190000_harden_zatca_submission_chain.php');
    (fn () => $this->carryOverChains())->call($migration);

    $chain = chainOf($this->company);
    expect($chain->last_icv)->toBe(8)
        ->and($chain->last_invoice_hash)->toBe(legacyPih($legacyHash))
        ->and($invoice->fresh()->zatca_chain_id)->toBe($chain->id)
        ->and(ZatcaCompanySettings::for($this->company->fresh())->csid())->toBe(base64_encode('test-csid'));

    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $reported = zatca()->processPostedInvoice($invoice->fresh());

    expect($reported->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($reported->zatca_icv)->toBe(8)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->sole()->sha256)->toBe(hash('sha256', $legacyXml));
    Http::assertSent(fn (Request $request) => $request->data()['invoice'] === base64_encode($legacyXml));

    $next = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'L-2'));
    expect($next->zatca_icv)->toBe(9)
        ->and($next->zatca_previous_hash)->toBe(expectedPih($legacyHash));
});

// PIH encoding (BR-KSA-26)
it('signs three consecutive invoices with each PIH equal to the previous invoice digest value', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    $invoices = collect(['H-1', 'H-2', 'H-3'])->map(fn ($n) => zatca()->processPostedInvoice(chainTestInvoice($this->company, $n)));
    $store = app(ZatcaDocumentStore::class);
    $xml = $invoices->map(fn ($invoice) => $store->readVerified($store->latest($invoice, ZatcaArtifact::KIND_SIGNED)));

    expect($invoices->pluck('zatca_icv')->all())->toBe([1, 2, 3])
        ->and($invoices[0]->zatca_previous_hash)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);

    foreach ([1, 2] as $i) {
        $previous = $invoices[$i - 1]->zatca_invoice_hash;

        expect($invoices[$i]->zatca_previous_hash)->toBe($previous)
            ->and(strlen((string) base64_decode($invoices[$i]->zatca_previous_hash, true)))->toBe(32)
            ->and($xml[$i - 1])->toContain('<ds:DigestValue>'.$previous.'</ds:DigestValue>')
            ->and($xml[$i])->toContain('>'.$previous.'</cbc:EmbeddedDocumentBinaryObject>');
    }

    expect(chainOf($this->company)->last_invoice_hash)->toBe($invoices[2]->zatca_invoice_hash)
        ->and(ZatcaCompanySettings::for($this->company->fresh())->previousInvoiceHash())->toBe($invoices[2]->zatca_invoice_hash);
});

it('continues a chain written with the old base64(hex) encoding without touching its history', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    $first = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'E-1'));
    $second = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'E-2'));
    $chain = chainOf($this->company);

    // The state an existing install is in: history and head in the old encoding.
    DB::table('zatca_chain_entries')->where('zatca_chain_id', $chain->id)->where('icv', 2)->update(['previous_invoice_hash' => legacyPih($first->zatca_invoice_hash)]);
    DB::table('invoices')->where('id', $second->id)->update(['zatca_previous_hash' => legacyPih($first->zatca_invoice_hash)]);
    DB::table('zatca_chains')->where('id', $chain->id)->update(['last_invoice_hash' => legacyPih($second->zatca_invoice_hash)]);

    $history = DB::table('zatca_chain_entries')->where('zatca_chain_id', $chain->id)->orderBy('icv')->get()->toJson();
    $files = ZatcaArtifact::query()->orderBy('id')->get(['path', 'sha256'])->toJson();

    expect(ZatcaCompanySettings::for($this->company->fresh())->previousInvoiceHash())->toBe($second->zatca_invoice_hash);

    $third = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'E-3'));

    expect($third->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($third->zatca_icv)->toBe(3)
        ->and($third->zatca_previous_hash)->toBe($second->zatca_invoice_hash)
        ->and(chainOf($this->company)->last_invoice_hash)->toBe($third->zatca_invoice_hash)
        ->and(DB::table('zatca_chain_entries')->where('zatca_chain_id', $chain->id)->where('icv', '<', 3)->orderBy('icv')->get()->toJson())->toBe($history)
        ->and(ZatcaArtifact::query()->where('documentable_id', '!=', $third->id)->orderBy('id')->get(['path', 'sha256'])->toJson())->toBe($files)
        ->and($second->fresh()->zatca_previous_hash)->toBe(legacyPih($first->zatca_invoice_hash));

    foreach (ZatcaArtifact::query()->get() as $artifact) {
        expect(hash('sha256', app(ZatcaDocumentStore::class)->readVerified($artifact)))->toBe($artifact->sha256);
    }
});

it('leaves a corrected chain alone when the legacy carry-over runs again', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);
    $invoice = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'M-1'));
    $before = chainOf($this->company)->only(['id', 'last_icv', 'last_invoice_hash']);

    ZatcaCompanySettings::for($this->company->fresh())->merge(['icv' => 40, 'previous_invoice_hash' => legacyPih($invoice->zatca_invoice_hash)]);
    $migration = require database_path('migrations/2026_12_22_190000_harden_zatca_submission_chain.php');
    (fn () => $this->carryOverChains())->call($migration);

    expect(chainOf($this->company)->only(['id', 'last_icv', 'last_invoice_hash']))->toBe($before)
        ->and($before['last_invoice_hash'])->toBe($invoice->zatca_invoice_hash)
        ->and(ZatcaChain::query()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('stays continuous if an older release writes the head in the old encoding again', function () {
    Http::fake(['*/invoices/reporting/single' => Http::response(reportedResponse(), 200)]);

    $first = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'B-1'));
    $chain = chainOf($this->company);
    DB::table('zatca_chains')->where('id', $chain->id)->update(['last_invoice_hash' => legacyPih($first->zatca_invoice_hash)]);

    $second = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'B-2'));

    expect($second->zatca_icv)->toBe(2)
        ->and($second->zatca_previous_hash)->toBe($first->zatca_invoice_hash);
});

it('hands out unique ICVs with an unbroken PIH chain across stale workers and mixed outcomes', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(reportedResponse(), 200)
        ->push(rejectedResponse(), 400)
        ->pushFailedConnection()
        ->push(['message' => 'down'], 503)
        ->push(reportedResponse(), 200)]);

    foreach (range(1, 5) as $n) {
        zatca()->processPostedInvoice(chainTestInvoice($this->company->fresh(), 'K-'.$n));
    }

    $entries = ZatcaChainEntry::query()->where('zatca_chain_id', chainOf($this->company)->id)->orderBy('icv')->get();
    expect($entries->pluck('icv')->all())->toBe([1, 2, 3, 4, 5])
        ->and($entries->pluck('icv')->unique()->count())->toBe(5)
        ->and($entries[0]->previous_invoice_hash)->toBe(InvoiceHashCalculator::BOOTSTRAP_PIH);

    foreach ($entries->slice(1) as $i => $entry) {
        expect($entry->previous_invoice_hash)->toBe($entries[$i - 1]->invoice_hash);
    }
});

it('refuses to record a slot whose PIH or ICV does not continue the chain', function () {
    $ledger = app(ZatcaChainLedger::class);
    $chain = $ledger->active($this->company, ZatcaCompanySettings::for($this->company));
    $invoice = chainTestInvoice($this->company, 'G-1');
    $hash = base64_encode(hash('sha256', 'G-1', true));

    expect(fn () => DB::transaction(function () use ($ledger, $chain, $invoice, $hash) {
        ['chain' => $locked, 'icv' => $icv] = $ledger->lockNext($chain);
        $ledger->append($locked, $icv, legacyPih($hash), $invoice, (string) Str::uuid(), $hash);
    }))->toThrow(LogicException::class, 'PIH');

    expect(fn () => DB::transaction(function () use ($ledger, $chain, $invoice, $hash) {
        ['chain' => $locked, 'icv' => $icv, 'previous_hash' => $pih] = $ledger->lockNext($chain);
        $ledger->append($locked, $icv + 1, $pih, $invoice, (string) Str::uuid(), $hash);
    }))->toThrow(LogicException::class, 'moved');

    expect($chain->fresh()->last_icv)->toBe(0)
        ->and($chain->fresh()->last_invoice_hash)->toBeNull()
        ->and(ZatcaChainEntry::query()->count())->toBe(0);
});
