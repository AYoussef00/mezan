<?php

namespace App\Hr\Support;

use Closure;
use Throwable;

/**
 * Single entry point from the core app into the HR module.
 *
 * Callers outside App\Hr must go through this gateway so an HR failure can be
 * reported and swallowed ({@see config('hr.fail_soft')}) without taking down
 * sales, purchasing, or GL screens.
 */
final class HrGateway
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  T|null  $fallback
     * @return T|null
     */
    public function call(Closure $callback, mixed $fallback = null): mixed
    {
        if (! config('hr.enabled', true)) {
            return $fallback;
        }

        try {
            return $callback();
        } catch (Throwable $e) {
            if (! config('hr.fail_soft', true)) {
                throw $e;
            }

            report($e);

            return $fallback;
        }
    }

    public function enabled(): bool
    {
        return (bool) config('hr.enabled', true);
    }
}
