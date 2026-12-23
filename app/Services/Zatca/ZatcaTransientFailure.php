<?php

namespace App\Services\Zatca;

use RuntimeException;

/**
 * Thrown by submission jobs so the queue retries with backoff. The document's
 * chain slot is already fixed; a retry resends the same signed XML.
 */
final class ZatcaTransientFailure extends RuntimeException {}
