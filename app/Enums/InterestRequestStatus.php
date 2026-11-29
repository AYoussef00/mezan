<?php

namespace App\Enums;

enum InterestRequestStatus: string
{
    case New = 'new';
    case Reviewed = 'reviewed';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => __('New'),
            self::Reviewed => __('Reviewed'),
            self::Closed => __('Closed'),
        };
    }

    /** Flux badge color. */
    public function color(): string
    {
        return match ($this) {
            self::New => 'red',
            self::Reviewed => 'sky',
            self::Closed => 'zinc',
        };
    }

    public function isNew(): bool
    {
        return $this === self::New;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $c) => [$c->value => $c->label()])->all();
    }
}
