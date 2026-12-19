<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Non-destructive write guards. Existing rows are not rewritten.
 * Initial posting stays legal: documents and journals are sealed from draft,
 * and journal lines are stamped only by that one parent flip.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}|null> */
    private const DOCUMENTS = [
        'invoices' => ['invoice_lines', 'invoice_id'],
        'bills' => ['bill_lines', 'bill_id'],
        'credit_memos' => ['credit_memo_lines', 'credit_memo_id'],
        'vendor_credits' => ['vendor_credit_lines', 'vendor_credit_id'],
        'cheques' => ['cheque_lines', 'cheque_id'],
        'deposits' => ['deposit_lines', 'deposit_id'],
        'customer_receipts' => ['receipt_applications', 'customer_receipt_id'],
        'bill_payments' => ['bill_payment_applications', 'bill_payment_id'],
        'sales_receipts' => ['sales_receipt_lines', 'sales_receipt_id'],
        'expenses' => ['expense_lines', 'expense_id'],
        'transfers' => null,
        'stock_adjustments' => ['stock_adjustment_lines', 'stock_adjustment_id'],
        'tax_return_payments' => null,
    ];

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
        'stripe_payment_intent_id',
        'stripe_fee_cents',
    ];

    private const JOURNAL_MUTABLE = [
        'voided_at',
        'voided_by_user_id',
        'reversed_by_entry_id',
        'updated_at',
    ];

    private const LINE_SEAL = [
        'is_posted',
        'entry_date',
        'updated_at',
    ];

    private const LINE_CLEARING = [
        'cleared_at',
        'bank_reconciliation_id',
        'updated_at',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $this->journalTriggers();

        foreach (self::DOCUMENTS as $header => $child) {
            $this->documentTriggers($header);
            if ($child !== null) {
                $this->childTriggers($header, $child[0], $child[1]);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach ($this->triggerNames() as $name) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
        }
    }

    /** @return list<string> */
    private function triggerNames(): array
    {
        $names = [
            'journal_entries_posted_update',
            'journal_entries_posted_delete',
            'journal_entries_stamp_lines',
            'journal_lines_posted_insert',
            'journal_lines_posted_update',
            'journal_lines_posted_delete',
        ];

        foreach (self::DOCUMENTS as $header => $child) {
            $names[] = $header.'_posted_update';
            $names[] = $header.'_posted_delete';
            if ($child !== null) {
                $names[] = $child[0].'_posted_insert';
                $names[] = $child[0].'_posted_update';
                $names[] = $child[0].'_posted_delete';
            }
        }

        return $names;
    }

    private function journalTriggers(): void
    {
        $frozen = $this->changed('journal_entries', self::JOURNAL_MUTABLE);

        DB::unprepared(<<<SQL
            CREATE TRIGGER journal_entries_posted_update
            BEFORE UPDATE ON journal_entries
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 AND OLD.is_posted = 1 THEN
                    IF NEW.is_posted <> 1 OR {$frozen} THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable';
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_entries_posted_delete
            BEFORE DELETE ON journal_entries
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 AND OLD.is_posted = 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable';
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_entries_stamp_lines
            AFTER UPDATE ON journal_entries
            FOR EACH ROW
            BEGIN
                IF OLD.is_posted = 0 AND NEW.is_posted = 1 THEN
                    UPDATE journal_lines
                    SET is_posted = 1, entry_date = NEW.entry_date
                    WHERE journal_entry_id = NEW.id;
                END IF;
            END
        SQL);

        $financial = $this->changed('journal_lines', self::LINE_SEAL);
        $uncleared = $this->changed('journal_lines', self::LINE_CLEARING);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_lines_posted_insert
            BEFORE INSERT ON journal_lines
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1
                    AND EXISTS (SELECT 1 FROM journal_entries WHERE id = NEW.journal_entry_id AND is_posted = 1) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable';
                END IF;
            END
        SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER journal_lines_posted_update
            BEFORE UPDATE ON journal_lines
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 THEN
                    IF EXISTS (SELECT 1 FROM journal_entries WHERE id = NEW.journal_entry_id AND is_posted = 1)
                        AND NOT (OLD.journal_entry_id <=> NEW.journal_entry_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable';
                    ELSEIF OLD.is_posted = 0
                        AND NEW.is_posted = 1
                        AND EXISTS (SELECT 1 FROM journal_entries WHERE id = OLD.journal_entry_id AND is_posted = 1) THEN
                        IF {$financial} THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable';
                        END IF;
                    ELSEIF OLD.is_posted = 1
                        OR EXISTS (SELECT 1 FROM journal_entries WHERE id = OLD.journal_entry_id AND is_posted = 1) THEN
                        IF NEW.is_posted <> 1 OR {$uncleared} THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable';
                        END IF;
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_lines_posted_delete
            BEFORE DELETE ON journal_lines
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1
                    AND (OLD.is_posted = 1 OR EXISTS (SELECT 1 FROM journal_entries WHERE id = OLD.journal_entry_id AND is_posted = 1)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable';
                END IF;
            END
        SQL);
    }

    private function documentTriggers(string $table): void
    {
        $posted = $this->postedPredicate($table, 'OLD');
        $frozen = $this->changed($table, self::DOCUMENT_MUTABLE);
        $statusReset = Schema::hasColumn($table, 'status')
            ? " OR NEW.status = 'draft'"
            : '';

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_update
            BEFORE UPDATE ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 AND {$posted} THEN
                    IF {$frozen}{$statusReset} THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial documents are immutable';
                    END IF;
                END IF;
            END
        SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_delete
            BEFORE DELETE ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 AND {$posted} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial documents are immutable';
                END IF;
            END
        SQL);
    }

    private function childTriggers(string $header, string $table, string $foreignKey): void
    {
        $newPosted = $this->postedPredicate($header, 'parent');
        $oldPosted = $this->postedPredicate($header, 'parent');

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_insert
            BEFORE INSERT ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1
                    AND EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = NEW.{$foreignKey} AND {$newPosted}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial document lines are immutable';
                END IF;
            END
        SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_update
            BEFORE UPDATE ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1 AND (
                    EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = OLD.{$foreignKey} AND {$oldPosted})
                    OR EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = NEW.{$foreignKey} AND {$newPosted})
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial document lines are immutable';
                END IF;
            END
        SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_delete
            BEFORE DELETE ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1
                    AND EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = OLD.{$foreignKey} AND {$oldPosted}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial document lines are immutable';
                END IF;
            END
        SQL);
    }

    private function postedPredicate(string $table, string $alias): string
    {
        $parts = [];
        if (Schema::hasColumn($table, 'journal_entry_id')) {
            $parts[] = "{$alias}.journal_entry_id IS NOT NULL";
        }
        if (Schema::hasColumn($table, 'posted_at')) {
            $parts[] = "{$alias}.posted_at IS NOT NULL";
        }
        if (Schema::hasColumn($table, 'voided_at')) {
            $parts[] = "{$alias}.voided_at IS NOT NULL";
        }
        if (Schema::hasColumn($table, 'status')) {
            $parts[] = "({$alias}.status IS NOT NULL AND {$alias}.status <> 'draft')";
        }
        if (Schema::hasColumn($table, 'is_posted')) {
            $parts[] = "{$alias}.is_posted = 1";
        }

        return '('.implode(' OR ', $parts).')';
    }

    /**
     * @param  list<string>  $mutable
     */
    private function changed(string $table, array $mutable): string
    {
        $checks = [];
        foreach (Schema::getColumnListing($table) as $column) {
            if (! in_array($column, $mutable, true)) {
                $checks[] = "NOT (NEW.`{$column}` <=> OLD.`{$column}`)";
            }
        }

        return $checks === [] ? '0' : '('.implode(' OR ', $checks).')';
    }
};
