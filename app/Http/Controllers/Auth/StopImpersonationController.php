<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Users\ImpersonateUser;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\Auth\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StopImpersonationController extends Controller
{
    public function __invoke(Request $request, ImpersonateUser $impersonator): RedirectResponse
    {
        $returnCompanyId = Impersonation::returnCompanyId();

        $admin = $impersonator->stop();

        if ($returnCompanyId !== null) {
            $company = Company::query()->find($returnCompanyId);
            if ($company !== null && $admin->belongsToCompany($company)) {
                $admin->switchCompany($company);

                return redirect()->route('users.index', ['company' => $company->slug]);
            }
        }

        if ($admin->currentCompany !== null) {
            return redirect()->route('dashboard', ['company' => $admin->currentCompany->slug]);
        }

        return redirect()->route('admin.users');
    }
}
