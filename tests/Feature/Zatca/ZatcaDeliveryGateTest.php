<?php

use App\Actions\Sales\SendInvoiceReminder;
use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\CreditMemoStatus;
use App\Enums\ZatcaErrorClass;
use App\Enums\ZatcaSubmissionStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\ReminderTier;
use App\Models\User;
use App\Models\ZatcaArtifact;
use App\Models\ZatcaSubmissionLog;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Services\Zatca\ZatcaDeliveryGate;
use App\Services\Zatca\ZatcaDocumentStore;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| A standard document may reach the buyer once Cleared, or once Reported
| through the Reporting API because the Clearance API answered 303 (E-invoicing
| Detailed Technical Guidelines, FAQ pp. 70 and 77). The second case rests on
| evidence written at the time: the response flag, the audit trail, and the
| intact signed XML. All ZATCA traffic here is mocked.
*/

const GATE_BUYER_VAT = '310175397400003';

/**
 * Invoices in each submission outcome, produced by the real submission flow.
 */
function gateInvoice(Company $company, string $number, string $outcome = 'fallback'): Invoice
{
    test()->zatcaAnswers = match ($outcome) {
        'cleared' => ['clearance' => 'accepts', 'reporting' => 'reported'],
        'fallback' => ['clearance' => 'disabled', 'reporting' => 'reported'],
        'rejected' => ['clearance' => 'disabled', 'reporting' => 'rejected'],
        'unknown' => ['clearance' => 'disabled', 'reporting' => 'timeout'],
        'invalid' => ['clearance' => 'disabled', 'reporting' => 'no_status'],
        'pending' => ['clearance' => 'down', 'reporting' => 'reported'],
    };

    $invoice = chainTestInvoice($company, $number, GATE_BUYER_VAT);
    $invoice->contact->forceFill(['email' => strtolower($number).'@buyer.test'])->save();

    return zatca()->processPostedInvoice($invoice->fresh());
}

function gateCreditNote(Company $company, string $number): CreditMemo
{
    test()->zatcaAnswers = ['clearance' => 'disabled', 'reporting' => 'reported'];
    app()->instance('current_company', $company);

    $contact = Contact::create(['display_name' => 'Customer '.$number, 'is_customer' => true, 'tax_number' => GATE_BUYER_VAT, 'billing_line1' => 'King Fahd Rd', 'billing_city' => 'Riyadh', 'billing_postal_code' => '12345']);
    $memo = CreditMemo::create([
        'contact_id' => $contact->id,
        'credit_memo_no' => $number,
        'credit_memo_date' => now()->toDateString(),
        'currency_code' => 'SAR',
        'subtotal_cents' => 10000,
        'tax_cents' => 1500,
        'total_cents' => 11500,
    ]);
    $memo->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->value('id'),
        'description' => 'Return',
        'quantity' => '1',
        'unit_price_cents' => 10000,
        'line_subtotal_cents' => 10000,
        'line_tax_cents' => 1500,
        'line_total_cents' => 11500,
        'line_order' => 0,
    ]);
    $memo->forceFill(['status' => CreditMemoStatus::Posted, 'zatca_status' => ZatcaSubmissionStatus::Queued])->save();

    return zatca()->processPostedCreditMemo($memo->fresh());
}

function gateSignedArtifact(Invoice|CreditMemo $document): ZatcaArtifact
{
    return ZatcaArtifact::query()
        ->where('documentable_type', $document->getMorphClass())
        ->where('documentable_id', $document->id)
        ->where('kind', ZatcaArtifact::KIND_SIGNED)
        ->sole();
}

function gateEmbeddedQr(string $xml): string
{
    preg_match("#<cbc:ID>QR</cbc:ID>\s*<cac:Attachment>\s*<cbc:EmbeddedDocumentBinaryObject[^>]*>([^<]+)<#", $xml, $match);

    return $match[1] ?? '';
}

function gateStaff(Company $company): User
{
    $user = User::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    return $user;
}

function gateReminderMail(Company $company, Invoice $invoice): array
{
    Notification::fake();
    $tier = ReminderTier::ensureDefaultsFor($company)->first();
    $invoice->forceFill(['reminders_enabled' => true])->save();

    $sent = app(SendInvoiceReminder::class)->handle($company, $invoice->fresh(), $tier, bypassOptIn: true);

    $mail = null;
    Notification::assertSentOnDemand(InvoiceReminderNotification::class, function (InvoiceReminderNotification $notification) use (&$mail) {
        $mail = $notification->toMail(new AnonymousNotifiable);

        return true;
    });

    return ['sent' => $sent, 'attachments' => $mail->rawAttachments, 'html' => (string) $mail->render()];
}

/**
 * Every customer-facing path, asked about the same invoice.
 *
 * @return array<string, bool>
 */
function gateDecisions(Company $company, Invoice $invoice): array
{
    $invoice = $invoice->fresh();
    $staff = gateStaff($company);

    $staffPrint = test()->actingAs($staff)->get(route('invoices.print', ['company' => $company->slug, 'invoice' => $invoice->id]))->status();
    $public = test()->get(route('invoices.public', ['token' => $invoice->publicToken()]))->status();

    test()->actingAs($invoice->contact, 'customer');
    $portalPdf = test()->get(route('portal.invoices.pdf', ['company' => $company->slug, 'invoice' => $invoice->id]))->status();
    $portalPage = Livewire::test('pages::portal.invoice', ['company' => $company, 'invoice' => $invoice->fresh()]);

    app()->instance('current_company', $company);
    Notification::fake();
    try {
        app(SendInvoiceToCustomer::class)->handle($company, $invoice->fresh(), ['buyer@example.test'], 'Hello', bypassOptIn: true);
        $emailed = true;
    } catch (ValidationException) {
        $emailed = false;
    }

    $reminder = gateReminderMail($company, $invoice);

    return [
        'gate' => ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()),
        'staff_print' => $staffPrint === 200,
        'public_page' => $public === 200,
        'portal_pdf' => $portalPdf === 200,
        'portal_page_pdf_button' => str_contains($portalPage->html(), 'portal-invoice-pdf'),
        'portal_page_lines' => str_contains($portalPage->html(), 'Unit price'),
        'email' => $emailed,
        'reminder_pdf' => $reminder['sent'] && count($reminder['attachments']) === 1,
    ];
}

beforeEach(function () {
    Storage::fake('local');
    $this->company = chainTestCompany();
    $this->zatcaAnswers = ['clearance' => 'disabled', 'reporting' => 'reported'];

    Http::fake(function (ClientRequest $request) {
        $answer = str_contains($request->url(), '/invoices/clearance/') ? $this->zatcaAnswers['clearance'] : $this->zatcaAnswers['reporting'];

        return match ($answer) {
            'accepts' => zatcaClearanceAccepts()($request),
            'disabled' => Http::response(['message' => 'clearance disabled (test double)'], 303, ['Location' => 'https://fatoora.example.test/invoices/reporting/single']),
            'down' => Http::response(['message' => 'down'], 503),
            'reported' => Http::response(reportedResponse(), 200),
            'rejected' => Http::response(rejectedResponse(), 400),
            'timeout' => Http::failedConnection('timed out'),
            'no_status' => Http::response(['validationResults' => ['status' => 'PASS', 'warningMessages' => [], 'errorMessages' => []]], 200),
        };
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// 1. Normal clearance
it('delivers a cleared standard invoice', function () {
    $cleared = gateInvoice($this->company, 'G-CLR', 'cleared');

    expect($cleared->zatca_status)->toBe(ZatcaSubmissionStatus::Cleared)
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($cleared))->toBeTrue();
});

it('keeps delivering a cleared standard invoice without artifacts, as before', function () {
    $invoice = gateInvoice($this->company, 'G-LEGACY', 'pending');
    DB::table('zatca_artifacts')->where('documentable_id', $invoice->id)->delete();
    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::Cleared, 'zatca_error_class' => null])->save();

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeTrue();
});

// 2. Clearance-disabled fallback
it('delivers a standard invoice reported after a clearance 303, keeping it Reported', function () {
    $invoice = gateInvoice($this->company, 'G-FB');

    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($invoice->zatca_response['clearance_disabled'])->toBeTrue()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice))->toBeTrue();
});

// 3. Reported without the clearance-disabled evidence
it('does not deliver a Reported standard invoice without the clearance-disabled evidence', function (Closure $tamper) {
    $invoice = gateInvoice($this->company, 'G-NOFLAG');
    $tamper($invoice);

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();
})->with([
    'flag missing' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_response' => ['status' => 'REPORTED']])->save()],
    'flag false' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_response' => ['clearance_disabled' => false]])->save()],
    'flag as a string' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_response' => ['clearance_disabled' => 'true']])->save()],
    'no response at all' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_response' => null])->save()],
]);

it('does not deliver on a flag written without a fallback on the audit trail', function () {
    $invoice = gateInvoice($this->company, 'G-FORGED', 'pending');
    expect($invoice->zatca_status)->toBe(ZatcaSubmissionStatus::SubmissionUnknown);

    $invoice->forceFill([
        'zatca_status' => ZatcaSubmissionStatus::Reported,
        'zatca_error_class' => null,
        'zatca_response' => ['clearance_disabled' => true, 'status' => 'REPORTED'],
    ])->save();

    expect(gateSignedArtifact($invoice)->path)->toBe($invoice->fresh()->zatca_xml_path)
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();
});

// 4, 5, 6. Rejected, unknown and invalid answers after the fallback
it('does not deliver after a fallback that did not end Reported', function (string $outcome, ZatcaSubmissionStatus $status, ZatcaErrorClass $errorClass) {
    $invoice = gateInvoice($this->company, 'G-'.strtoupper($outcome), $outcome);

    expect($invoice->zatca_status)->toBe($status)
        ->and($invoice->zatca_error_class)->toBe($errorClass)
        ->and(ZatcaSubmissionLog::query()->where('documentable_id', $invoice->id)->where('operation', 'clearance_disabled_fallback')->exists())->toBeTrue()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice))->toBeFalse();
})->with([
    'rejected' => ['rejected', ZatcaSubmissionStatus::Rejected, ZatcaErrorClass::Validation],
    'submission unknown' => ['unknown', ZatcaSubmissionStatus::SubmissionUnknown, ZatcaErrorClass::NetworkUnknown],
    'invalid response' => ['invalid', ZatcaSubmissionStatus::RequiresManualIntervention, ZatcaErrorClass::InvalidResponse],
]);

it('does not deliver a fallback invoice that was later sent to manual review', function () {
    $invoice = gateInvoice($this->company, 'G-REVIEW');
    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::RequiresManualIntervention, 'zatca_error_class' => ZatcaErrorClass::ArtifactIntegrity])->save();
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();

    $invoice->forceFill(['zatca_status' => ZatcaSubmissionStatus::Reported])->save();
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();
});

// 7. Missing signed artifact
it('does not deliver a fallback invoice whose signed XML is missing', function (Closure $remove) {
    $invoice = gateInvoice($this->company, 'G-MISSING');
    $remove(gateSignedArtifact($invoice));

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();
})->with([
    'file deleted' => [fn (ZatcaArtifact $artifact) => Storage::disk($artifact->disk)->delete($artifact->path)],
    'artifact record gone' => [fn (ZatcaArtifact $artifact) => DB::table('zatca_artifacts')->where('id', $artifact->id)->delete()],
]);

// 8. Corrupted artifact or hash
it('does not deliver a fallback invoice whose signed XML no longer matches', function (Closure $tamper) {
    $invoice = gateInvoice($this->company, 'G-CORRUPT');
    $tamper($invoice, gateSignedArtifact($invoice));

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeFalse();
})->with([
    'file altered' => [fn (Invoice $invoice, ZatcaArtifact $artifact) => Storage::disk($artifact->disk)->put($artifact->path, preg_replace('#(<cbc:PayableAmount[^>]*>)[^<]+#', '${1}1.00', (string) Storage::disk($artifact->disk)->get($artifact->path), 1))],
    'file altered and its sha256 re-recorded' => [function (Invoice $invoice, ZatcaArtifact $artifact) {
        $altered = preg_replace('#(<cbc:PayableAmount[^>]*>)[^<]+#', '${1}1.00', (string) Storage::disk($artifact->disk)->get($artifact->path), 1);
        Storage::disk($artifact->disk)->put($artifact->path, $altered);
        DB::table('zatca_artifacts')->where('id', $artifact->id)->update(['sha256' => hash('sha256', $altered)]);
    }],
    'file replaced with garbage' => [fn (Invoice $invoice, ZatcaArtifact $artifact) => Storage::disk($artifact->disk)->put($artifact->path, 'not xml')],
    'recorded sha256 changed' => [fn (Invoice $invoice, ZatcaArtifact $artifact) => DB::table('zatca_artifacts')->where('id', $artifact->id)->update(['sha256' => str_repeat('0', 64)])],
    'invoice hash changed' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_invoice_hash' => base64_encode(str_repeat("\0", 32))])->save()],
    'QR differs from the signed XML' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_qr' => base64_encode('another qr')])->save()],
    'document points at another file' => [fn (Invoice $invoice) => $invoice->forceFill(['zatca_xml_path' => 'zatca/xml/elsewhere.xml'])->save()],
]);

// 9. Tenant isolation
it('keeps delivery decisions and evidence inside the tenant', function () {
    $invoice = gateInvoice($this->company, 'G-TENANT');
    $other = chainTestCompany('300000000000004', 'EGS-2');
    $outsider = gateStaff($other);

    $this->actingAs($outsider)
        ->get(route('invoices.print', ['company' => $other->slug, 'invoice' => $invoice->id]))
        ->assertNotFound();

    $stranger = Contact::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'display_name' => 'Stranger', 'is_customer' => true, 'email' => 's@x.test']);
    $this->actingAs($stranger, 'customer')
        ->get(route('portal.invoices.pdf', ['company' => $this->company->slug, 'invoice' => $invoice->id]))
        ->assertNotFound();

    // Evidence filed under another company does not count.
    $forged = gateInvoice($other, 'G-TENANT-B', 'pending');
    $forged->forceFill(['zatca_status' => ZatcaSubmissionStatus::Reported, 'zatca_error_class' => null, 'zatca_response' => ['clearance_disabled' => true]])->save();
    foreach (['clearance_disabled_fallback' => [null, 303], 'reported_clearance_disabled' => [ZatcaSubmissionStatus::Reported->value, 200]] as $operation => [$to, $http]) {
        ZatcaSubmissionLog::query()->create([
            'company_id' => $this->company->id,
            'documentable_type' => $forged->getMorphClass(),
            'documentable_id' => $forged->id,
            'document_uuid' => $forged->uuid,
            'icv' => $forged->zatca_icv,
            'operation' => $operation,
            'attempt' => 1,
            'status_to' => $to,
            'http_status' => $http,
        ]);
    }

    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($forged->fresh()))->toBeFalse()
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($invoice->fresh()))->toBeTrue();
});

// 10. Simplified invoices
it('leaves simplified invoices on the QR rule', function () {
    $this->zatcaAnswers = ['clearance' => 'disabled', 'reporting' => 'reported'];
    $reported = zatca()->processPostedInvoice(chainTestInvoice($this->company, 'G-SIMP'));
    expect($reported->zatca_document_type->isStandard())->toBeFalse()
        ->and($reported->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and(ZatcaDeliveryGate::invoiceMayBeDelivered($reported))->toBeTrue();

    // No artifact or audit evidence is needed, and an unknown outcome still delivers once the QR exists.
    DB::table('zatca_artifacts')->where('documentable_id', $reported->id)->delete();
    $reported->forceFill(['zatca_status' => ZatcaSubmissionStatus::SubmissionUnknown])->save();
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($reported->fresh()))->toBeTrue();

    $reported->forceFill(['zatca_qr' => null])->save();
    expect(ZatcaDeliveryGate::invoiceMayBeDelivered($reported->fresh()))->toBeFalse();
});

// 11. The PDF carries the original signed document
it('renders and prints a fallback invoice from its original signed XML, which stays untouched', function () {
    $invoice = gateInvoice($this->company, 'G-PDF');
    $artifact = gateSignedArtifact($invoice);
    $store = app(ZatcaDocumentStore::class);
    $signed = $store->readVerified($artifact);

    expect($invoice->zatca_xml_path)->toBe($artifact->path)
        ->and(gateEmbeddedQr($signed))->toBe($invoice->zatca_qr)
        ->and(app(InvoicePdfRenderer::class)->html($this->company, $invoice))->toContain('alt="ZATCA QR"');

    $this->actingAs(gateStaff($this->company))
        ->get(route('invoices.print', ['company' => $this->company->slug, 'invoice' => $invoice->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $after = $invoice->fresh();
    expect($after->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($after->zatca_response['clearance_disabled'])->toBeTrue()
        ->and($store->readVerified(gateSignedArtifact($after)))->toBe($signed)
        ->and(ZatcaArtifact::query()->where('kind', ZatcaArtifact::KIND_CLEARED)->exists())->toBeFalse()
        ->and(ZatcaSubmissionLog::query()->where('documentable_id', $invoice->id)->where('status_to', ZatcaSubmissionStatus::Cleared->value)->exists())->toBeFalse();
});

// 12. Every delivery path agrees
it('applies the same decision on every delivery path', function (string $outcome, bool $deliverable) {
    $invoice = gateInvoice($this->company, 'G-ALL-'.strtoupper($outcome), $outcome);
    $statusBefore = $invoice->zatca_status;

    expect(gateDecisions($this->company, $invoice))->toBe([
        'gate' => $deliverable,
        'staff_print' => $deliverable,
        'public_page' => $deliverable,
        'portal_pdf' => $deliverable,
        'portal_page_pdf_button' => $deliverable,
        'portal_page_lines' => $deliverable,
        'email' => $deliverable,
        'reminder_pdf' => $deliverable,
    ])->and($invoice->fresh()->zatca_status)->toBe($statusBefore);
})->with([
    'cleared' => ['cleared', true],
    'clearance-disabled fallback' => ['fallback', true],
    'awaiting clearance' => ['pending', false],
    'rejected' => ['rejected', false],
    'submission unknown' => ['unknown', false],
    'invalid response' => ['invalid', false],
]);

it('hides the staff print and send actions on the same decision', function (string $outcome, bool $deliverable) {
    $invoice = gateInvoice($this->company, 'G-STAFF-'.strtoupper($outcome), $outcome);
    $this->actingAs(gateStaff($this->company));

    $html = Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])->html();

    expect(str_contains($html, 'print-invoice-button'))->toBe($deliverable)
        ->and(str_contains($html, 'send-invoice-button'))->toBe($deliverable);
})->with([
    'fallback' => ['fallback', true],
    'awaiting clearance' => ['pending', false],
]);

// Payment reminders
it('still sends the payment reminder for an invoice awaiting clearance, without the document', function () {
    $invoice = gateInvoice($this->company, 'G-REM-WAIT', 'pending');

    $reminder = gateReminderMail($this->company, $invoice);

    expect($reminder['sent'])->toBeTrue()
        ->and($reminder['attachments'])->toBe([])
        ->and($reminder['html'])->not->toContain('/pdf')
        ->and($reminder['html'])->not->toContain('/i/')
        ->and($reminder['html'])->toContain('View &amp; pay invoice');
});

it('attaches the invoice PDF to the payment reminder once the clearance-disabled fallback is proven', function () {
    $invoice = gateInvoice($this->company, 'G-REM-FB');

    $reminder = gateReminderMail($this->company, $invoice);

    expect($reminder['sent'])->toBeTrue()
        ->and($reminder['attachments'])->toHaveCount(1)
        ->and($reminder['attachments'][0]['name'])->toBe('invoice-G-REM-FB.pdf')
        ->and($reminder['attachments'][0]['options']['mime'])->toBe('application/pdf');
});

it('keeps the portal invoice page payable but shows no document until it may be delivered', function () {
    $invoice = gateInvoice($this->company, 'G-PORTAL', 'pending');
    $this->actingAs($invoice->contact, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSeeHtml('data-test="portal-invoice-pending"')
        ->assertSeeHtml('data-test="portal-invoice-balance"')
        ->assertSee('115.00')
        ->assertDontSeeHtml('portal-invoice-pdf')
        ->assertDontSee('Unit price')
        ->assertDontSee('Service');

    Livewire::test('pages::portal.dashboard', ['company' => $this->company])
        ->assertSee('G-PORTAL')
        ->assertDontSeeHtml('portal-invoice-row-pdf');

    expect(fn () => Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])->set('deliverable', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

// Standard credit notes follow the same rule
it('delivers a standard credit note only with the same clearance-disabled evidence', function () {
    $memo = gateCreditNote($this->company, 'G-CN');

    expect($memo->zatca_status)->toBe(ZatcaSubmissionStatus::Reported)
        ->and($memo->zatca_response['clearance_disabled'])->toBeTrue()
        ->and(ZatcaDeliveryGate::creditMemoMayBeDelivered($memo))->toBeTrue();

    $this->actingAs(gateStaff($this->company))
        ->get(route('credit-memos.print', ['company' => $this->company->slug, 'credit_memo' => $memo->id]))
        ->assertOk();

    Storage::disk('local')->delete(gateSignedArtifact($memo)->path);
    expect(ZatcaDeliveryGate::creditMemoMayBeDelivered($memo->fresh()))->toBeFalse();

    $this->get(route('credit-memos.print', ['company' => $this->company->slug, 'credit_memo' => $memo->id]))
        ->assertForbidden();
});
