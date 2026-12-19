<?php

namespace App\Enums;

/**
 * How a closed period treats posting. Both stored values refuse the posting.
 * Warn remains readable for companies saved before the lock became strict.
 */
enum PeriodLockMode: string
{
    /** Refuse the posting. Reopen the period or move the lock date to post again. */
    case Block = 'block';

    /** Legacy value. Posting is refused the same way as Block. */
    case Warn = 'warn';

    public function label(): string
    {
        return match ($this) {
            self::Block => __('Block'),
            self::Warn => __('Warn and confirm'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Block => __('Refuse posting, editing, or voiding on or before the lock date. Reopen the period or the fiscal year to post again.'),
            self::Warn => __('Refuse posting on or before the lock date. A confirmation no longer opens the period.'),
        };
    }
}
