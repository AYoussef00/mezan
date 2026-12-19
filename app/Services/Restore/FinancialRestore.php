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
    private array $sourceTables;

    /** @var array<string, bool> */
    private array $financialTables = [];

    public function __construct(private readonly int $companyId, private readonly IdMapper $ids)
    {
        $this->sourceTables = array_column(BackupTableRegistry::tables(), 'table', 'model');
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
            $payload[$column] = $this->mapped($parent, $original[$column]);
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
        $id = $this->mapped($table, $original['id']);
        $values = $this->sealValues($payload);
        if ($table === 'journal_entries') {
            foreach (['reverses_entry_id', 'reversed_by_entry_id'] as $key) {
                if (isset($original[$key])) {
                    $values[$key] = $this->mapped($table, $original[$key]);
                }
            }
            if (isset($original['source_id'])) {
                $source = $this->sourceTables[$original['source_type'] ?? ''] ?? null;
                // Excluded staging data (e.g. bank imports) has no local id.
                $values['source_id'] = $source ? $this->mapped($source, $original['source_id']) : null;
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

    private function mapped(string $table, mixed $oldId): int
    {
        if (is_int($oldId) || (is_string($oldId) && ctype_digit($oldId))) {
            $id = $this->ids->get($table, (int) $oldId);
            if ($id !== null) {
                return $id;
            }
        }

        throw new BundleValidationException("Unresolved financial reference to {$table}.");
    }
}
