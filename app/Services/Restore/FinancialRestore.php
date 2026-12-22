<?php

namespace App\Services\Restore;

use App\Services\Backup\BackupTableRegistry;
use App\Services\Restore\Exceptions\BundleValidationException;
use Illuminate\Support\Facades\DB;

/** One fresh tenant, inside CompanyImporter's transaction. Never re-post through
 * the business services: the archive already contains balances and audit rows.
 */
final class FinancialRestore
{
    private const SEAL_COLUMNS = [
        'status', 'is_posted', 'posted_at', 'posted_by_user_id', 'voided_at',
        'voided_by_user_id', 'journal_entry_id', 'reversed_by_entry_id',
        'reverses_entry_id', 'source_id', 'deleted_at',
    ];

    /** @var array<string, string> */
    private array $sourceTables = [];

    /** @var array<string, bool> */
    private array $financialTables = [];

    public function __construct(private readonly int $companyId, private readonly IdMapper $ids)
    {
        foreach (BackupTableRegistry::tables() as $entry) {
            $this->sourceTables[$entry['model']] = $entry['table'];
            if ($entry['group'] === 'inventory') {
                $this->financialTables[$entry['table']] = true;
            }
        }
        foreach (BackupTableRegistry::FINANCIAL_HEADERS as $header => $child) {
            $this->financialTables[$header] = true;
            if ($child) {
                $this->financialTables[$child[0]] = true;
            }
        }
    }

    public function requiresMapping(string $table): bool
    {
        return isset($this->financialTables[$table]) || str_starts_with($table, 'opening_balance_');
    }

    /**
     * @param  array<string,mixed>  $original
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function stage(string $table, array $original, array $payload): array
    {
        if (! $this->requiresMapping($table)) {
            return $payload;
        }

        // An unmapped id might exist on this instance, even in another
        // company's draft. Never allow a restore to attach a child there.
        foreach (RowTransformer::PARENT_FK_MAP[$table] ?? [] as $column => $parent) {
            if (! isset($original[$column]) || isset(RowTransformer::DEFERRED_FK_COLUMNS[$table][$column])
                || ($table === 'journal_entries' && in_array($column, ['reverses_entry_id', 'reversed_by_entry_id'], true))) {
                continue;
            }
            $payload[$column] = $this->ids->requireId($parent, $original[$column]);
        }

        if ($table === 'stock_movements') {
            // source_line_id has no *_type of its own. For transfers the
            // event is the source, but the line belongs to its transfer.
            $source = $this->sourceTables[$original['source_type'] ?? ''] ?? null;
            $lines = $source === 'stock_transfer_events'
                ? 'stock_transfer_lines'
                : (BackupTableRegistry::FINANCIAL_HEADERS[$source][0] ?? null);
            if (isset($original['source_id'])) {
                $payload['source_id'] = $source ? $this->ids->requireId($source, $original['source_id']) : null;
            }
            if (isset($original['source_line_id'])) {
                $payload['source_line_id'] = $lines ? $this->ids->requireId($lines, $original['source_line_id']) : null;
            }
        }

        if ($table === 'journal_lines') {
            $payload['is_posted'] = false;
        }
        if (! array_key_exists($table, BackupTableRegistry::FINANCIAL_HEADERS)) {
            return $payload;
        }
        if (! isset($original['id']) || $this->ids->has($table, (int) $original['id'])) {
            throw new BundleValidationException("Missing or duplicate financial header id in {$table}.");
        }

        foreach ($this->sealValues($payload) as $column => $value) {
            $payload[$column] = match ($column) {
                'status' => 'draft',
                'is_posted' => false,
                default => null,
            };
        }

        return $payload;
    }

    /**
     * Re-read headers once all ids exist, rather than holding an extra copy of
     * every posting in memory. The database validates and stamps journal lines
     * on the single parent flip. No write targets an id from the source file.
     *
     * @param  array<string,mixed>  $original
     * @param  array<string,mixed>  $payload
     */
    public function seal(string $table, array $original, array $payload): void
    {
        $id = $this->ids->requireId($table, $original['id']);
        $values = $this->sealValues($payload);
        if ($table === 'journal_entries') {
            foreach (['reverses_entry_id', 'reversed_by_entry_id'] as $key) {
                if (isset($original[$key])) {
                    $values[$key] = $this->ids->requireId($table, $original[$key]);
                }
            }
            if (isset($original['source_id'])) {
                $source = $this->sourceTables[$original['source_type'] ?? ''] ?? null;
                // Excluded staging data (e.g. bank imports) has no local id.
                $values['source_id'] = $source ? $this->ids->requireId($source, $original['source_id']) : null;
            }
        }

        if ($values !== []) {
            DB::table($table)->where('company_id', $this->companyId)->where('id', $id)->update($values);
        }
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function sealValues(array $payload): array
    {
        return array_intersect_key($payload, array_flip(self::SEAL_COLUMNS));
    }
}
