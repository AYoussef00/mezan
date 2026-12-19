<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use RuntimeException;

class PostedRecordLockedException extends RuntimeException implements ClientSafeException
{
    public function __construct(string $message = 'This posted record cannot be changed.')
    {
        parent::__construct($message);
    }

    public function clientSafeMessage(): string
    {
        return 'This posted record cannot be changed.';
    }
}
