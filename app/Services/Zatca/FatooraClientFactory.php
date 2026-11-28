<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;

final class FatooraClientFactory
{
    public function make(ZatcaEnvironment $environment): FatooraClient
    {
        return new FatooraClient($environment);
    }
}
