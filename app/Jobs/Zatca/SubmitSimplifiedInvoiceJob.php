<?php

namespace App\Jobs\Zatca;

use App\Models\Invoice;
use App\Services\Zatca\ZatcaSubmissionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitSimplifiedInvoiceJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $invoiceId) {}

    public function handle(ZatcaSubmissionService $zatca): void
    {
        $invoice = Invoice::query()->withoutGlobalScopes()->find($this->invoiceId);
        if ($invoice === null) {
            return;
        }

        $zatca->processPostedInvoice($invoice);
    }
}
