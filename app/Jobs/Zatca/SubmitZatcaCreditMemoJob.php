<?php

namespace App\Jobs\Zatca;

use App\Models\CreditMemo;
use App\Services\Zatca\ZatcaSubmissionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitZatcaCreditMemoJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $creditMemoId) {}

    public function handle(ZatcaSubmissionService $zatca): void
    {
        $memo = CreditMemo::query()->withoutGlobalScopes()->find($this->creditMemoId);
        if ($memo === null) {
            return;
        }

        $zatca->processPostedCreditMemo($memo);
    }
}
