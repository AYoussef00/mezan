<?php

namespace App\Services\Posting;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Lets the journal form correct a posted manual entry in place. Posted rows stay
 * sealed for every other writer; this scope is the one exception, and it lasts
 * only for the duration of the correcting action.
 */
final class PostedJournalEdit
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(Closure $callback): mixed
    {
        self::$depth++;

        if (self::$depth === 1 && DB::getDriverName() === 'mysql') {
            DB::statement('SET @lineledger_posted_guard_bypass = 1');
        }

        try {
            return $callback();
        } finally {
            self::$depth--;

            if (self::$depth === 0 && DB::getDriverName() === 'mysql') {
                DB::statement('SET @lineledger_posted_guard_bypass = NULL');
            }
        }
    }

    public static function allowed(): bool
    {
        return self::$depth > 0;
    }
}
