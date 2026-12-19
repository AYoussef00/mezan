<?php

namespace App\Http\Controllers\Invoices;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Scopes\CompanyScope;
use App\Support\Locales;
use Illuminate\View\View;

class PublicInvoiceController extends Controller
{
    public function __invoke(string $token): View
    {
        $invoice = Invoice::withoutGlobalScope(CompanyScope::class)
            ->with(['company', 'contact'])
            ->where('public_token', $token)
            ->firstOrFail();

        abort_unless(\App\Services\Zatca\ZatcaDeliveryGate::invoiceMayBeDelivered($invoice), 403, \App\Services\Zatca\ZatcaDeliveryGate::denialMessage());

        $statusLabel = match ($invoice->status) {
            InvoiceStatus::Paid => 'مدفوعة',
            InvoiceStatus::Partial => 'مدفوعة جزئياً',
            InvoiceStatus::Posted => 'صادرة',
            InvoiceStatus::Void => 'ملغاة',
            default => 'مسودة',
        };

        // The scanned page is Arabic. Set the locale for the rest of this
        // request so the view translates when it renders, not only inside a
        // callback that restores English before the response is sent.
        Locales::apply('ar');

        return view('invoices.public', [
            'invoice' => $invoice,
            'company' => $invoice->company,
            'statusLabel' => $statusLabel,
            'verified' => $invoice->status !== InvoiceStatus::Void,
        ]);
    }
}
