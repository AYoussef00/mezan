<?php

namespace App\Observers;

use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Exceptions\Posting\PostedRecordLockedException;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\BillPayment;
use App\Models\BillPaymentApplication;
use App\Models\Cheque;
use App\Models\ChequeLine;
use App\Models\CreditMemo;
use App\Models\CreditMemoLine;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\ReceiptApplication;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;
use App\Models\SalesReceiptPayment;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentLine;
use App\Models\TaxReturnPayment;
use App\Models\Transfer;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;
use App\Services\Posting\PostedJournalEdit;
use App\Services\Posting\PostingGuard;
use Illuminate\Database\Eloquent\Model;

final class PostedRecordObserver
{
    /** @var list<string> */
    public const DOCUMENT_MODELS = [
        Invoice::class,
        Bill::class,
        CreditMemo::class,
        VendorCredit::class,
        Cheque::class,
        Deposit::class,
        CustomerReceipt::class,
        BillPayment::class,
        SalesReceipt::class,
        Expense::class,
        Transfer::class,
        StockAdjustment::class,
        TaxReturnPayment::class,
    ];

    /** @var array<class-string<Model>, array{class-string<Model>, string}> */
    public const LINE_PARENTS = [
        InvoiceLine::class => [Invoice::class, 'invoice_id'],
        BillLine::class => [Bill::class, 'bill_id'],
        CreditMemoLine::class => [CreditMemo::class, 'credit_memo_id'],
        VendorCreditLine::class => [VendorCredit::class, 'vendor_credit_id'],
        ChequeLine::class => [Cheque::class, 'cheque_id'],
        DepositLine::class => [Deposit::class, 'deposit_id'],
        SalesReceiptLine::class => [SalesReceipt::class, 'sales_receipt_id'],
        SalesReceiptPayment::class => [SalesReceipt::class, 'sales_receipt_id'],
        ExpenseLine::class => [Expense::class, 'expense_id'],
        StockAdjustmentLine::class => [StockAdjustment::class, 'stock_adjustment_id'],
        ReceiptApplication::class => [CustomerReceipt::class, 'customer_receipt_id'],
        BillPaymentApplication::class => [BillPayment::class, 'bill_payment_id'],
    ];

    /** Columns a posted document may still change for settlement, void, compliance and delivery. */
    private const DOCUMENT_MUTABLE = [
        'status',
        'amount_paid_cents',
        'reconciled_cents',
        'voided_at',
        'voided_by_user_id',
        'updated_at',
        'reminders_enabled',
        'public_token',
        'uuid',
        'zatca_document_type',
        'zatca_status',
        'zatca_icv',
        'zatca_invoice_hash',
        'zatca_previous_hash',
        'zatca_qr',
        'zatca_xml_path',
        'zatca_submitted_at',
        'zatca_response',
        'zatca_chain_id',
        'zatca_attempts',
        'zatca_lease_until',
        'zatca_error_class',
        'stripe_payment_intent_id',
        'stripe_fee_cents',
    ];

    private const JOURNAL_MUTABLE = [
        'voided_at',
        'voided_by_user_id',
        'reversed_by_entry_id',
        'updated_at',
    ];

    private const LINE_CLEARING = [
        'cleared_at',
        'bank_reconciliation_id',
        'updated_at',
    ];

    public function updating(Model $model): void
    {
        if ($model instanceof JournalEntry) {
            if (! PostedJournalEdit::allowed()) {
                $this->guardJournalUpdate($model);
            }

            return;
        }

        if ($model instanceof JournalLine) {
            if (! PostedJournalEdit::allowed()) {
                $this->guardJournalLineUpdate($model);
            }

            return;
        }

        if (isset(self::LINE_PARENTS[$model::class])) {
            $this->guardLineParents($model, moving: true);

            return;
        }

        if (in_array($model::class, self::DOCUMENT_MODELS, true)) {
            $this->guardDocumentUpdate($model);
        }
    }

    public function creating(Model $model): void
    {
        if ($model instanceof JournalLine) {
            if (! PostedJournalEdit::allowed() && $this->journalPosted((int) $model->journal_entry_id)) {
                throw new PostedRecordLockedException;
            }

            return;
        }

        if (isset(self::LINE_PARENTS[$model::class])) {
            $this->guardLineParents($model, moving: false);
        }
    }

    public function deleting(Model $model): void
    {
        if ($model instanceof JournalEntry) {
            if ($this->persistedJournalPosted($model)) {
                throw new PostedRecordLockedException;
            }

            return;
        }

        if ($model instanceof JournalLine) {
            if (PostedJournalEdit::allowed()) {
                return;
            }

            $persisted = JournalLine::query()->whereKey($model->getKey())->first();
            if ($persisted !== null && ((bool) $persisted->is_posted || $this->journalPosted((int) $persisted->journal_entry_id))) {
                throw new PostedRecordLockedException;
            }

            return;
        }

        if (isset(self::LINE_PARENTS[$model::class])) {
            $this->guardLineParents($model, moving: false);

            return;
        }

        if (in_array($model::class, self::DOCUMENT_MODELS, true) && $this->persistedDocumentLocked($model)) {
            throw PostedDocumentDeletionException::for($model);
        }
    }

    private function guardJournalUpdate(JournalEntry $entry): void
    {
        if (! $this->persistedJournalPosted($entry)) {
            return;
        }

        foreach (array_keys($entry->getDirty()) as $attribute) {
            if (! in_array($attribute, self::JOURNAL_MUTABLE, true)) {
                throw new PostedRecordLockedException;
            }
        }
    }

    private function guardJournalLineUpdate(JournalLine $line): void
    {
        $persisted = JournalLine::query()->whereKey($line->getKey())->first();
        $posted = $persisted !== null && (
            (bool) $persisted->is_posted
            || $this->journalPosted((int) $persisted->journal_entry_id)
            || $this->journalPosted((int) $line->journal_entry_id)
        );

        if (! $posted) {
            return;
        }

        foreach (array_keys($line->getDirty()) as $attribute) {
            if (! in_array($attribute, self::LINE_CLEARING, true)) {
                throw new PostedRecordLockedException;
            }
        }
    }

    private function guardDocumentUpdate(Model $document): void
    {
        if (! $this->persistedDocumentLocked($document)) {
            return;
        }

        $dirty = $document->getDirty();

        foreach (array_keys($dirty) as $attribute) {
            if (! in_array($attribute, self::DOCUMENT_MUTABLE, true)) {
                throw new PostedRecordLockedException;
            }
        }

        if (array_key_exists('status', $dirty)) {
            $status = $dirty['status'];
            if ($status instanceof \BackedEnum) {
                $status = $status->value;
            }
            if ($status === 'draft') {
                throw new PostedRecordLockedException;
            }
        }
    }

    private function guardLineParents(Model $line, bool $moving): void
    {
        [$parentClass, $foreignKey] = self::LINE_PARENTS[$line::class];
        $parentIds = [(int) $line->getAttribute($foreignKey)];

        if ($moving) {
            $parentIds[] = (int) $line->getOriginal($foreignKey);
        }

        foreach (array_unique(array_filter($parentIds)) as $parentId) {
            $parent = $parentClass::withoutGlobalScopes()->find($parentId);
            if ($parent !== null && PostingGuard::locked($parent)) {
                throw new PostedRecordLockedException;
            }
        }
    }

    private function persistedDocumentLocked(Model $document): bool
    {
        $persisted = $document->newQueryWithoutScopes()->whereKey($document->getKey())->first();

        return $persisted !== null && PostingGuard::locked($persisted);
    }

    private function persistedJournalPosted(JournalEntry $entry): bool
    {
        $persisted = JournalEntry::withoutGlobalScopes()->whereKey($entry->getKey())->first();

        return $persisted !== null && ($persisted->isPosted() || $persisted->isVoided());
    }

    private function journalPosted(int $entryId): bool
    {
        if ($entryId < 1) {
            return false;
        }

        return (bool) JournalEntry::withoutGlobalScopes()->whereKey($entryId)->value('is_posted');
    }
}
