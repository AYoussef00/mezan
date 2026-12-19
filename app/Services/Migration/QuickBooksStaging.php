<?php

namespace App\Services\Migration;

use App\Models\DataMigrationRun;
use App\Support\Storage\StorageDisks;
use App\Support\Storage\TemporaryLocalFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Store the exact bytes reviewed, not temporary upload names or client-supplied
 * rows. Only the manifest goes in step_results; large exports stay streamable.
 */
final class QuickBooksStaging
{
    public function store(ImportContext $ctx, array $paths): array
    {
        $source = [
            'disk' => StorageDisks::backups(),
            'batch' => (string) Str::uuid(),
            'hashes' => [],
            'account_listing' => $ctx->accountTypesPath !== null,
            'format' => $ctx->sourceFormat,
            'auto_create' => $ctx->autoCreateAccounts,
            'link_names' => $ctx->linkContactNames,
            'reconstruct' => $ctx->reconstructDocuments,
            'original_dates' => $ctx->useOriginalDates,
        ];
        if ($ctx->accountTypesPath !== null) {
            $paths[] = $ctx->accountTypesPath;
        }

        $directory = $this->directory($ctx->run, $source);
        try {
            foreach (array_values($paths) as $index => $path) {
                $stream = fopen($path, 'rb');
                if (! $stream) {
                    throw new RuntimeException('Could not read import source.');
                }
                try {
                    $source['hashes'][] = hash_file('sha256', $path);
                    if (! Storage::disk($source['disk'])->put("$directory/$index", $stream)) {
                        throw new RuntimeException('Could not store import source.');
                    }
                } finally {
                    fclose($stream);
                }
            }
        } catch (Throwable $e) {
            $this->discard($ctx->run, $source);
            throw $e;
        }

        return $source;
    }

    public function withFiles(DataMigrationRun $run, array $source, callable $callback): mixed
    {
        $directory = $this->directory($run, $source);
        $paths = array_map(fn ($index) => "$directory/$index", array_keys($source['hashes']));

        return TemporaryLocalFile::withAll($source['disk'], $paths, function (array $local) use ($source, $callback) {
            foreach ($local as $index => $path) {
                if (! is_file($path) || hash_file('sha256', $path) !== $source['hashes'][$index]) {
                    throw new RuntimeException('Staged file missing or changed. Upload it again.');
                }
            }
            $listing = $source['account_listing'] ? array_pop($local) : null;

            return $callback($local, $listing);
        });
    }

    public function discardAfterCommit(DataMigrationRun $run, array $source): void
    {
        DB::afterCommit(fn () => $this->discard($run, $source));
    }

    public function discard(DataMigrationRun $run, array $source): void
    {
        try {
            $directory = $this->directory($run, $source);
            Storage::disk($source['disk'])->deleteDirectory($directory);
        } catch (Throwable $e) {
            // Never tell the caller a successful posting failed because of cleanup.
            report($e);
        }
    }

    private function directory(DataMigrationRun $run, array $source): string
    {
        if (! Str::isUuid($run->generation()) || ! Str::isUuid($source['batch'])) {
            throw new RuntimeException('Invalid staging identity.');
        }

        return "migrations/{$run->company_id}/{$run->generation()}/{$source['batch']}";
    }
}
