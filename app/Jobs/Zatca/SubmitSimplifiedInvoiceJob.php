<?php

namespace App\Jobs\Zatca;

/**
 * @deprecated Use {@see SubmitZatcaInvoiceJob}. Kept so queued payloads and older
 * call sites keep resolving after the B2B/clearance expansion.
 */
class SubmitSimplifiedInvoiceJob extends SubmitZatcaInvoiceJob
{
    //
}
