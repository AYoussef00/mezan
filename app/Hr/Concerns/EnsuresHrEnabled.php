<?php

namespace App\Hr\Concerns;

use App\Models\Company;

trait EnsuresHrEnabled
{
    protected function ensureHrEnabled(Company $company): void
    {
        abort_unless($company->usesHr(), 404);
    }
}
