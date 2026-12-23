<?php

namespace App\Jobs\Zatca;

use App\Models\CreditMemo;
use App\Services\Zatca\ZatcaSubmissionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitZatcaCreditMemoJob implements ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue, Queueable, RetriesZatcaSubmission, SerializesModels;

    public function __construct(public int $creditMemoId) {}

    public function handle(ZatcaSubmissionService $zatca): void
    {
        $memo = $this->findDocument();
        if ($memo === null) {
            return;
        }

        $this->settleAttempt($zatca->processPostedCreditMemo($memo));
    }

    protected function documentId(): int
    {
        return $this->creditMemoId;
    }

    protected function findDocument(): ?CreditMemo
    {
        return CreditMemo::query()->withoutGlobalScopes()->find($this->creditMemoId);
    }
}
