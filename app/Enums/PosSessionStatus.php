<?php

namespace App\Enums;

enum PosSessionStatus: string
{
    case Open = 'open';
    case Closed = 'closed';

    public function label(): string
    {
        return __('pos.session_status.'.$this->value);
    }
}
