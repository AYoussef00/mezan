<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Enums\PayRunStatus;
use App\Hr\Models\PayRunLine;
use App\Hr\Support\HrPayrollJurisdiction;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\View\View;

class PrintPayslipController extends Controller
{
    public function __invoke(Company $company, PayRunLine $hrPayRunLine): View
    {
        abort_unless(HrPayrollJurisdiction::supports($company), 404);
        abort_unless($hrPayRunLine->company_id === $company->id, 404);

        $hrPayRunLine->loadMissing(['payRun', 'employeeProfile.contact', 'employeeProfile.department', 'employeeProfile.position']);

        abort_if($hrPayRunLine->payRun === null, 404);
        abort_if($hrPayRunLine->payRun->status === PayRunStatus::Draft, 404);

        return view('hr.payslip', [
            'company' => $company,
            'line' => $hrPayRunLine,
            'payRun' => $hrPayRunLine->payRun,
            'profile' => $hrPayRunLine->employeeProfile,
            'snapshot' => is_array($hrPayRunLine->snapshot) ? $hrPayRunLine->snapshot : [],
        ]);
    }
}
