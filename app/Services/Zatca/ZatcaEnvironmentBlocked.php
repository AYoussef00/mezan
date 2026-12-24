<?php

namespace App\Services\Zatca;

use RuntimeException;

/**
 * A ZATCA request was refused before it was sent: the environment or its
 * base URL is not allowed here. Nothing reached ZATCA.
 */
final class ZatcaEnvironmentBlocked extends RuntimeException {}
