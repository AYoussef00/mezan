<?php

namespace App\Hr\Concerns;

use App\Hr\Support\HrPayrollJurisdiction;
use App\Models\Company;

trait EnsuresHrPayrollEnabled
{
    use EnsuresHrEnabled;

    protected function ensureHrPayrollEnabled(Company $company): void
    {
        $this->ensureHrEnabled($company);
        abort_unless(HrPayrollJurisdiction::supports($company), 404);
    }
}
