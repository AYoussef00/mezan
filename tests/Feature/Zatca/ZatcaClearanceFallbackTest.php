<?php

use App\Enums\ZatcaEnvironment;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Jobs\Zatca\SubmitZatcaInvoiceJob;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaSubmissionLog;
use App\Services\Zatca\FatooraClient;
use App\Services\Zatca\ZatcaDeliveryGate;
use App\Services\Zatca\ZatcaDocumentStore;
use App\Services\Zatca\ZatcaSubmissionService;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| Clearance-disabled handling follows the E-invoicing Detailed Technical
| Guidelines (FAQ pp. 70 and 77): a standard document sent to the Clearance
| API while clearance is off gets a 303 and must be sent to the Reporting API.
| All ZATCA traffic here is mocked.
*/

const FALLBACK_LOCATION = 'https://fatoora.example.test/e-invoicing/simulation/invoices/reporting/single';

function clearanceDisabledResponse(): PromiseInterface
{
    return Http::response(['message' => 'clearance disabled (test double)'], 303, ['Location' => FALLBACK_LOCATION]);
}

function standardInvoice(Company $company, string $number): Invoice
{
    return chainTestInvoice($company, $number, '310175397400003');
}

/**
 * Everything that identifies the signed document: none of it may change
 * between attempts or across the fallback.
 *
 * @return array<string, mixed>
 */
function signedIdentity(Invoice $invoice): array
{
    $artifact = ZatcaArtifact::query()->where('documentable_id', $invoice->id)->where('kind', ZatcaArtifact::KIND_SIGNED)->sole();
    $xml = app(ZatcaDocumentStore::class)->readVerified($artifact);
    preg_match('#<ds:SignatureValue>([^<]+)</ds:SignatureValue>#', $xml, $signature);
    preg_match('#<cbc:IssueTime>([^<]+)</cbc:IssueTime>#', $xml, $time);

    return [
        'uuid' => $invoice->uuid,
        'icv' => $invoice->zatca_icv,
        'pih' => $invoice->zatca_previous_hash,
        'hash' => $invoice->zatca_invoice_hash,
        'artifact' => $artifact->only(['id', 'path', 'sha256']),
        'xml' => $xml,
        'signature' => $signature[1] ?? null,
        'issue_time' => $time[1] ?? null,
    ];
}

/**
 * @return array<int, Request>
 */
function sentRequests(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->all();
}

beforeEach(function () {
    Storage::fake('local');
    $this->company = chainTestCompany();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1, 2. Redirects
it('sends clearance and reporting calls without redirect following and returns the 303 untouched', function () {
    $seen = [];
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen[] = ['url' => $request->url(), 'method' => $request->method(), 'allow_redirects' => $options['allow_redirects'] ?? 'default'];

        return Http::response(['message' => 'see other'], 303, ['Location' => FALLBACK_LOCATION]);
    });

    $client = new FatooraClient(ZatcaEnvironment::Simulation);
    $cleared = $client->clearInvoice('csid', 'secret', 'hash', 'uuid', base64_encode('<Invoice/>'));
    $reported = $client->reportInvoice('csid', 'secret', 'hash', 'uuid', base64_encode('<Invoice/>'));

    expect($seen)->toHaveCount(2)
        ->and(array_column($seen, 'allow_redirects'))->toBe([false, false])
        ->and(array_column($seen, 'method'))->toBe(['POST', 'POST'])
        ->and($cleared['http_status'])->toBe(303)
        ->and($cleared['location'])->toBe(FALLBACK_LOCATION)
        ->and($cleared['status'])->toBe('ERROR')
        ->and($reported['http_status'])->toBe(303)
        ->and($reported['location'])->toBe(FALLBACK_LOCATION);
});

it('relies on a Guzzle setting that really stops a 303 being turned into a GET', function () {
    // Guzzle's MockHandler is the transport here, so nothing leaves the
    // process; only this reserved .test host is let past the stray guard.
    Http::allowStrayRequests(['https://fatoora.example.test/*']);

    $stack = fn () => new MockHandler([
        new Psr7Response(303, ['Location' => FALLBACK_LOCATION]),
        new Psr7Response(405),
    ]);

    $following = $stack();
    $followed = Http::setHandler($following)->post('https://fatoora.example.test/invoices/clearance/single', ['invoice' => 'x']);
    expect($followed->status())->toBe(405)
        ->and($following->getLastRequest()?->getMethod())->toBe('GET');

    $strict = $stack();
    $kept = Http::withoutRedirecting()->setHandler($strict)->post('https://fatoora.example.test/invoices/clearance/single', ['invoice' => 'x']);
    expect($kept->status())->toBe(303)
        ->and($kept->header('Location'))->toBe(FALLBACK_LOCATION)
        ->and($strict->count())->toBe(1)
        ->and($strict->getLastRequest()?->getMethod())->toBe('POST');
});

// 3, 4, 5, 12. Clearance 303 falls back to Reporting with the identical document
it('reports a standard invoice through the Reporting API when clearance answers 303, sending the identical signed XML', function () {
    Http::fake([
        '*/invoices/clearance/single' => Http::sequence()->push(['message' => 'down'], 503)->pushResponse(clearanceDisabledResponse()),
        '*/invoices/reporting/single' => Http::response(reportedResponse(), 200),
    ]);

    $first = zatca()->processPostedInvoice(standardInvoice($this->company, 'CD-1'));
    expect($first->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown);
    $before = signedIdentity($first);

    $reported = zatca()->processPostedInvoice($first->fresh());

    expect($reported->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($reported->zatca_error_class)->toBeNull()
        ->and($reported->zatca_response['clearance_disabled'] ?? null)->toBeTrue()
        ->and($reported->zatca_xml_path)->toBe($before['artifact']['path'])
        ->and(signedIdentity($reported))->toBe($before)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->exists())->toBeFalse()
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->count())->toBe(1);

    $requests = sentRequests();
    expect($requests)->toHaveCount(3)
        ->and(str_contains($requests[1]->url(), '/invoices/clearance/single'))->toBeTrue()
        ->and(str_contains($requests[2]->url(), '/invoices/reporting/single'))->toBeTrue()
        ->and($requests[2]->method())->toBe('POST');

    foreach ($requests as $request) {
        expect(base64_decode($request->data()['invoice'], true))->toBe($before['xml'])
            ->and($request->data()['uuid'])->toBe($before['uuid'])
            ->and($request->data()['invoiceHash'])->toBe($before['hash'])
            ->and($request->header('Authorization'))->toBe($requests[0]->header('Authorization'));
    }

    $operations = ZatcaSubmissionLog::query()->where('documentable_id', $reported->id)->orderBy('id')->pluck('operation')->all();
    $fallback = ZatcaSubmissionLog::query()->where('documentable_id', $reported->id)->where('operation', 'clearance_disabled_fallback')->sole();
    expect($operations)->toContain('clearance_disabled_fallback', 'reported_clearance_disabled')
        ->and($fallback->http_status)->toBe(303)
        ->and($fallback->error_class)->toBe(ZatcaErrorClass::ClearanceDisabled->value)
        ->and($fallback->response['location'] ?? null)->toBe(FALLBACK_LOCATION);
});

it('only falls back for a 303 from the Clearance API', function () {
    Http::fake([
        '*/invoices/reporting/single' => clearanceDisabledResponse(),
        '*/invoices/clearance/single' => clearanceDisabledResponse(),
    ]);

    $simplified = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'CD-S'));
    expect($simplified->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($simplified->zatca_error_class)->toBe(ZatcaErrorClass::HttpClient);
    Http::assertSentCount(1);

    $standard = zatca()->processPostedInvoice(standardInvoice($this->company, 'CD-2'));
    expect($standard->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($standard->zatca_error_class)->toBe(ZatcaErrorClass::HttpClient)
        ->and($standard->zatca_status)->not->toBe(ZatcaSubmissionStatus::Cleared)
        ->and($standard->zatca_status)->not->toBe(ZatcaSubmissionStatus::Rejected);
    Http::assertSentCount(3);
});

// 10. Timeout during the fallback
it('keeps a fallback timeout as an unknown outcome and finishes it on the retry with the same document', function () {
    Http::fake([
        '*/invoices/clearance/single' => clearanceDisabledResponse(),
        '*/invoices/reporting/single' => Http::sequence()->pushFailedConnection('timed out')->push(reportedResponse(), 200),
    ]);
    $invoice = standardInvoice($this->company, 'CD-3');

    $job = (new SubmitZatcaInvoiceJob($invoice->id))->withFakeQueueInteractions();
    $job->handle(app(ZatcaSubmissionService::class));
    $job->assertReleased(delay: 60);

    $unknown = $invoice->fresh();
    $before = signedIdentity($unknown);
    expect($unknown->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown)
        ->and($unknown->zatca_error_class)->toBe(ZatcaErrorClass::NetworkUnknown);

    $done = zatca()->processPostedInvoice($unknown);
    expect($done->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and(signedIdentity($done))->toBe($before)
        ->and(chainOf($this->company)->last_icv)->toBe(1);
});

// 11. Rejection during the fallback
it('treats a Reporting rejection after the fallback as final and never resends it', function () {
    Http::fake([
        '*/invoices/clearance/single' => clearanceDisabledResponse(),
        '*/invoices/reporting/single' => Http::response(rejectedResponse(), 400),
    ]);

    $rejected = zatca()->processPostedInvoice(standardInvoice($this->company, 'CD-4'));
    expect($rejected->zatca_status)->toBe(ZatcaSubmissionStatus::Rejected)
        ->and($rejected->zatca_error_class)->toBe(ZatcaErrorClass::Validation);
    Http::assertSentCount(2);

    zatca()->processPostedInvoice($rejected->fresh());
    $this->artisan('zatca:recover', ['--resubmit' => true, '--invoice' => $rejected->id])->assertFailed();
    Http::assertSentCount(2);
    expect($rejected->fresh()->zatca_status)->toBe(ZatcaSubmissionStatus::Rejected);
});

// 6. Valid clearance
it('accepts a clearance whose returned document is the one sent, including accepted-with-warnings', function (int $status) {
    Http::fake(['*/invoices/clearance/single' => zatcaClearanceAccepts($status)]);

    $invoice = zatca()->processPostedInvoice(standardInvoice($this->company, 'CL-'.$status));
    $signed = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->sole();
    $cleared = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->sole();
    $store = app(ZatcaDocumentStore::class);

    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::Cleared)
        ->and($invoice->zatca_xml_path)->toBe($cleared->path)
        ->and($store->readVerified($cleared))->toBe(zatcaStampAsCleared($store->readVerified($signed)))
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice))->toBeTrue();
})->with([200, 202]);

// 7, 8, 12. Incomplete, malformed or mismatched clearance answers
it('does not clear an invoice when the clearance answer cannot be verified', function (Closure $clearedInvoice, string $reason) {
    Http::fake(['*/invoices/clearance/single' => fn (Request $request) => Http::response(array_filter([
        'clearanceStatus' => 'CLEARED',
        'clearedInvoice' => $clearedInvoice((string) base64_decode($request->data()['invoice'])),
        'validationResults' => ['status' => 'PASS', 'warningMessages' => [], 'errorMessages' => []],
    ], fn ($value) => $value !== null), 200)]);

    $invoice = standardInvoice($this->company, 'BAD-'.substr(md5($reason), 0, 6));
    $job = (new SubmitZatcaInvoiceJob($invoice->id))->withFakeQueueInteractions();
    $job->handle(app(ZatcaSubmissionService::class));
    $job->assertNotReleased();

    $result = $invoice->fresh();
    $signed = ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_SIGNED)->sole();
    $log = ZatcaSubmissionLog::query()->where('documentable_id', $invoice->id)->where('operation', 'invalid_clearance_response')->sole();

    expect($result->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($result->zatca_error_class)->toBe(ZatcaErrorClass::InvalidResponse)
        ->and($result->zatca_response['http_status'])->toBe(200)
        ->and($result->zatca_response['zatca_body']['clearanceStatus'])->toBe('CLEARED')
        ->and($result->zatca_xml_path)->toBe($signed->path)
        ->and(hash('sha256', app(ZatcaDocumentStore::class)->readVerified($signed)))->toBe($signed->sha256)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->exists())->toBeFalse()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($result))->toBeFalse()
        ->and($log->message)->toContain($reason);

    zatca()->processPostedInvoice($result);
    Http::assertSentCount(1);
})->with([
    'missing clearedInvoice' => [fn (string $xml) => null, 'missing'],
    'not base64' => [fn (string $xml) => '%%% not base64 %%%', 'base64'],
    'not XML' => [fn (string $xml) => base64_encode('cleared'), 'well-formed'],
    'other UUID' => [fn (string $xml) => base64_encode(preg_replace('#<cbc:UUID>[^<]+</cbc:UUID>#', '<cbc:UUID>00000000-0000-4000-8000-000000000000</cbc:UUID>', zatcaStampAsCleared($xml), 1)), 'UUID'],
    'other ICV' => [fn (string $xml) => base64_encode(preg_replace("#(<cbc:ID>ICV</cbc:ID>\s*<cbc:UUID>)\d+#", '${1}999', zatcaStampAsCleared($xml))), 'ICV'],
    'altered amount' => [fn (string $xml) => base64_encode(preg_replace('#(<cbc:PayableAmount[^>]*>)[^<]+#', '${1}1.00', zatcaStampAsCleared($xml), 1)), 'hash'],
    'no QR' => [fn (string $xml) => base64_encode(preg_replace("#<cac:AdditionalDocumentReference>\s*<cbc:ID>QR</cbc:ID>.*?</cac:AdditionalDocumentReference>#s", '', zatcaStampAsCleared($xml))), 'QR'],
]);

it('does not clear on a 2xx that carries no clearance status', function () {
    Http::fake(['*/invoices/clearance/single' => fn (Request $request) => Http::response([
        'clearedInvoice' => base64_encode(zatcaStampAsCleared((string) base64_decode($request->data()['invoice']))),
        'validationResults' => ['status' => 'PASS', 'warningMessages' => [], 'errorMessages' => []],
    ], 200)]);

    $invoice = zatca()->processPostedInvoice(standardInvoice($this->company, 'NS-1'));

    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($invoice->zatca_error_class)->toBe(ZatcaErrorClass::InvalidResponse)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->exists())->toBeFalse();
});

// 9. Reporting answers
it('reports only on an explicit REPORTED answer', function () {
    Http::fake(['*/invoices/reporting/single' => Http::sequence()
        ->push(['validationResults' => ['status' => 'PASS', 'warningMessages' => [], 'errorMessages' => []]], 200)
        ->push(reportedResponse(), 202)]);

    $vague = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'RP-1'));
    expect($vague->zatca_status)->toBe(ZatcaSubmissionStatus::RequiresManualIntervention)
        ->and($vague->zatca_error_class)->toBe(ZatcaErrorClass::InvalidResponse);

    $reported = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'RP-2'));
    expect($reported->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($reported->zatca_submitted_at)->not->toBeNull();
});
