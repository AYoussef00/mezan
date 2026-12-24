<?php

namespace App\Support\Accounting;

use Closure;

/**
 * Suggests the next free code for a new node in a coded tree (the chart of
 * accounts, cost centers). A node with numeric siblings continues their
 * sequence at the same width (1010, 1020 → 1021); the first child of a parent
 * extends the parent's code by two digits (01 → 0101 → 010101).
 */
final class TreeCode
{
    /**
     * @param  list<string>  $siblingCodes  codes already used under the same parent
     * @param  Closure(string): bool  $taken  whether a code is used anywhere in the tree
     */
    public static function next(?string $parentCode, array $siblingCodes, Closure $taken, string $rootSeed = '1'): string
    {
        $numeric = array_values(array_filter($siblingCodes, fn (string $code) => ctype_digit($code)));

        if ($numeric !== []) {
            usort($numeric, fn (string $a, string $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
            $last = end($numeric);
            $candidate = self::increment($last);
        } elseif ($parentCode !== null && $parentCode !== '') {
            $candidate = $parentCode.'01';
        } else {
            $candidate = $rootSeed;
        }

        for ($guard = 0; $guard < 1000 && $taken($candidate); $guard++) {
            $candidate = ctype_digit($candidate) ? self::increment($candidate) : $candidate.'1';
        }

        return $candidate;
    }

    private static function increment(string $code): string
    {
        return str_pad((string) ((int) $code + 1), strlen($code), '0', STR_PAD_LEFT);
    }
}
