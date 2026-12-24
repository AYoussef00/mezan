<?php

namespace App\Services\Zatca;

use RuntimeException;

/**
 * The stored ZATCA device identity is no longer the one a document was
 * about to be signed or sent with. Nothing was signed, chained or sent.
 */
final class ZatcaDeviceChanged extends RuntimeException {}
