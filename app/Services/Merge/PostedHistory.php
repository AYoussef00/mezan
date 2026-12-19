<?php

namespace App\Services\Merge;

use App\Models\OpeningBalanceState;
use App\Services\Backup\BackupTableRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Raw, unscoped reads: voided and soft-deleted documents still count. */
final class PostedHistory
{
    /**
     * Check only references that would move, before touching either record.
     *
     * @param  list<array{table:string, column:string}>  $references
     */
    public static function guardMerge(int $companyId, int $loserId, array $references): void
    {
        DB::table('companies')->where('id', $companyId)->lockForUpdate()->firstOrFail();

        $columns = [];
        foreach ($references as $ref) {
            $columns[$ref['table']][] = $ref['column'];
        }

        foreach (self::headers() as $header => $child) {
            if (isset($columns[$header])) {
                self::guardReferences($header, $header, $columns[$header], $loserId);
            }
            if ($child && isset($columns[$child[0]])) {
                self::guardReferences($header, $child[0], $columns[$child[0]], $loserId, $child[1]);
            }
        }

        foreach (['opening_balance_rows', 'opening_balance_details'] as $table) {
            foreach ($columns[$table] ?? [] as $column) {
                if (DB::table($table)->where($column, $loserId)->exists()
                    && ($reason = OpeningBalanceState::withoutGlobalScopes()->where('company_id', $companyId)
                        ->lockForUpdate()->first()?->readOnlyReason())) {
                    throw ValidationException::withMessages(['merge' => $reason]);
                }
            }
        }
    }

    public static function guardPurge(int $companyId): void
    {
        foreach (self::headers() as $header => $child) {
            $query = DB::table($header)->where("{$header}.company_id", $companyId);
            if ($header === 'journal_entries') {
                $query->leftJoin('journal_lines', 'journal_lines.journal_entry_id', '=', 'journal_entries.id');
            }
            if (self::posted($query, $header)->lockForUpdate()->first(["{$header}.id"])) {
                throw ValidationException::withMessages([
                    'purgeName' => __('An organization with posted financial history cannot be permanently deleted.'),
                ]);
            }
        }
    }

    /** @return array<string, array{string, string}|null> */
    private static function headers(): array
    {
        return BackupTableRegistry::FINANCIAL_HEADERS + [
            'donations' => null,
            'donation_receipts' => null,
            'grants' => null,
            'payroll_cheques' => null,
            'payroll_remittances' => null,
            'pay_runs' => ['pay_run_lines', 'pay_run_id'],
        ];
    }

    /** @param list<string> $columns */
    private static function guardReferences(string $header, string $table, array $columns, int $id, ?string $parentKey = null): void
    {
        $query = DB::table($header);
        if ($parentKey) {
            $query->join($table, "{$table}.{$parentKey}", '=', "{$header}.id");
        }
        // Match the exact scope of the registry UPDATE, even for a malformed
        // cross-company reference. No source id can be safely repointed there.
        $query->where(function (Builder $query) use ($columns, $table, $id) {
            foreach ($columns as $column) {
                $query->orWhere("{$table}.{$column}", $id);
            }
        });
        if (self::posted($query, $header)->lockForUpdate()->first(["{$header}.id"])) {
            throw ValidationException::withMessages([
                'merge' => __('This merge would change posted financial history.'),
            ]);
        }
    }

    private static function posted(Builder $query, string $header): Builder
    {
        return $query->where(function (Builder $q) use ($header) {
            $q->whereNotNull("{$header}.voided_at");
            if ($header !== 'donation_receipts') {
                $q->orWhereNotNull("{$header}.posted_at")->orWhereNotNull("{$header}.posted_by_user_id");
            }
            if ($header === 'journal_entries') {
                $q->orWhere('journal_entries.is_posted', true)
                    ->orWhere('journal_lines.is_posted', true)
                    ->orWhereNotNull('journal_entries.reversed_by_entry_id');

                return;
            }
            $q->orWhereNotNull($header === 'grants' ? 'grants.award_journal_entry_id' : "{$header}.journal_entry_id");
            if ($header !== 'stock_adjustments') {
                $q->orWhereNotIn("{$header}.status", $header === 'pay_runs' ? ['draft', 'calculated'] : ['draft']);
            }
        });
    }
}
