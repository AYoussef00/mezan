<?php

use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Reporting\InvoicePdfRenderer;

it('opens the printed invoice page without a login', function () {
    $company = Company::factory()->create([
        'name' => 'كيم كور',
        'tax_number' => '314966943100003',
    ]);
    app()->instance('current_company', $company);

    $customer = Contact::create([
        'display_name' => 'عميل التجربة',
        'is_customer' => true,
    ]);

    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'INV-QR-1',
        'invoice_date' => '2026-10-22',
        'due_date' => '2026-11-21',
        'status' => 'posted',
        'subtotal_cents' => 1600000,
        'tax_cents' => 240000,
        'total_cents' => 1840000,
        'currency_code' => 'SAR',
    ]);

    app()->forgetInstance('current_company');

    $this->get(route('invoices.public', ['token' => $invoice->publicToken()]))
        ->assertOk()
        ->assertSee('تم فحص الفاتورة بنجاح', false)
        ->assertSee('كيم كور', false)
        ->assertSee('عميل التجربة', false)
        ->assertSee('INV-QR-1', false)
        ->assertSee('314966943100003', false)
        ->assertSee('صادرة', false)
        ->assertSee('ميزان', false)
        ->assertDontSee('دفترة', false);

    $this->get('/i/'.str_repeat('a', 40))->assertNotFound();
});

it('prints a qr code that points at that public page', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $invoice = Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => 'INV-QR-2',
        'invoice_date' => '2026-10-22',
        'due_date' => '2026-11-21',
        'status' => 'posted',
        'subtotal_cents' => 10000,
        'tax_cents' => 0,
        'total_cents' => 10000,
    ]);

    $html = app(InvoicePdfRenderer::class)->html($company, $invoice->fresh());

    expect($invoice->fresh()->public_token)->toHaveLength(40)
        ->and($html)->toContain('Scan to verify this invoice')
        ->and($html)->toContain('data:image/png;base64,');

    app()->forgetInstance('current_company');
});
