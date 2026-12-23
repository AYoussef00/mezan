<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL write guards for posted financial records. The frozen column list is
 * read when a trigger is created, so a migration that adds columns to a
 * guarded table must refresh that table's triggers to freeze the new columns.
 * Initial posting stays legal: drafts are sealed by one parent flip.
 */
final class PostedGuardTriggers
{
    public const DOCUMENT_MUTABLE = [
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

    public static function supported(): bool
    {
        return DB::getDriverName() === 'mysql';
    }

    public static function refreshDocument(string $header, ?string $child = null, ?string $foreignKey = null): void
    {
        if (! self::supported()) {
            return;
        }

        self::dropDocument($header);
        self::document($header);

        if ($child !== null && $foreignKey !== null) {
            self::refreshChild($header, $child, $foreignKey);
        }
    }

    public static function refreshChild(string $header, string $child, string $foreignKey): void
    {
        if (! self::supported()) {
            return;
        }

        self::dropChild($child);
        self::child($header, $child, $foreignKey);
    }

    public static function dropDocument(string $header): void
    {
        if (! self::supported()) {
            return;
        }

        DB::unprepared("DROP TRIGGER IF EXISTS {$header}_posted_update");
        DB::unprepared("DROP TRIGGER IF EXISTS {$header}_posted_delete");
    }

    public static function dropChild(string $child): void
    {
        if (! self::supported()) {
            return;
        }

        foreach (['insert', 'update', 'delete'] as $event) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$child}_posted_{$event}");
        }
    }

    public static function journal(): void
    {
        $frozen = self::changed('journal_entries', self::JOURNAL_MUTABLE);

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

        $financial = self::changed('journal_lines', self::LINE_SEAL);
        $uncleared = self::changed('journal_lines', self::LINE_CLEARING);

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

    /** @return list<string> */
    public static function journalTriggerNames(): array
    {
        return [
            'journal_entries_posted_update',
            'journal_entries_posted_delete',
            'journal_entries_stamp_lines',
            'journal_lines_posted_insert',
            'journal_lines_posted_update',
            'journal_lines_posted_delete',
        ];
    }

    public static function document(string $table): void
    {
        $posted = self::postedPredicate($table, 'OLD');
        $frozen = self::changed($table, self::DOCUMENT_MUTABLE);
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

    public static function child(string $header, string $table, string $foreignKey): void
    {
        $parentPosted = self::postedPredicate($header, 'parent');

        DB::unprepared(<<<SQL
            CREATE TRIGGER {$table}_posted_insert
            BEFORE INSERT ON {$table}
            FOR EACH ROW
            BEGIN
                IF IFNULL(@lineledger_posted_guard_bypass, 0) <> 1
                    AND EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = NEW.{$foreignKey} AND {$parentPosted}) THEN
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
                    EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = OLD.{$foreignKey} AND {$parentPosted})
                    OR EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = NEW.{$foreignKey} AND {$parentPosted})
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
                    AND EXISTS (SELECT 1 FROM {$header} AS parent WHERE parent.id = OLD.{$foreignKey} AND {$parentPosted}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted financial document lines are immutable';
                END IF;
            END
        SQL);
    }

    private static function postedPredicate(string $table, string $alias): string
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
    private static function changed(string $table, array $mutable): string
    {
        $checks = [];
        foreach (Schema::getColumnListing($table) as $column) {
            if (! in_array($column, $mutable, true)) {
                $checks[] = "NOT (NEW.`{$column}` <=> OLD.`{$column}`)";
            }
        }

        return $checks === [] ? '0' : '('.implode(' OR ', $checks).')';
    }
}
