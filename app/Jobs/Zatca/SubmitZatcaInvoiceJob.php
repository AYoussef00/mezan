<?php

namespace App\Jobs\Zatca;

use App\Models\Invoice;
use App\Services\Zatca\ZatcaSubmissionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitZatcaInvoiceJob implements ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue, Queueable, RetriesZatcaSubmission, SerializesModels;

    public function __construct(public int $invoiceId) {}

    public function handle(ZatcaSubmissionService $zatca): void
    {
        $invoice = $this->findDocument();
        if ($invoice === null) {
            return;
        }

        $this->settleAttempt($zatca->processPostedInvoice($invoice));
    }

    protected function documentId(): int
    {
        return $this->invoiceId;
    }

    protected function findDocument(): ?Invoice
    {
        return Invoice::query()->withoutGlobalScopes()->find($this->invoiceId);
    }
}
