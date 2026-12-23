<?php

namespace App\Services\Pos;

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\User;

/**
 * Selling is a Sales permission. Setting up registers, pairing devices and
 * reviewing cash differences is reserved for the company's owners and admins.
 */
final class PosAccess
{
    public static function sells(User $user, Company $company): bool
    {
        return $company->posEnabled()
            && $company->sectionEnabled(Section::Customers)
            && $user->canAccessSection($company, Section::Customers);
    }

    public static function manages(User $user, Company $company): bool
    {
        return $company->posEnabled()
            && in_array($user->companyRole($company), [CompanyRole::Owner, CompanyRole::Admin], true);
    }
}
