<?php

namespace App\Services\Zatca;

use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\ZatcaRegulatoryPermission;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\Audit\AccountingAuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Who may see and change a company's ZATCA regulatory phase.
 *
 * Owners hold every permission. Admins view and read evidence, and manage only
 * with a grant. Accountants view, and read evidence only with a grant; they
 * can never manage. Custom members see nothing unless granted view. Platform
 * roles confer nothing here: access always goes through company membership.
 */
class ZatcaRegulatoryAccess
{
    public static function can(?User $user, Company $company, ZatcaRegulatoryPermission $permission): bool
    {
        if (! $user instanceof User || $company->trashed()) {
            return false;
        }

        $membership = $user->companyMembership($company);

        return $membership !== null && self::membershipCan($membership, $permission);
    }

    public static function authorize(?User $user, Company $company, ZatcaRegulatoryPermission $permission): void
    {
        if (! self::can($user, $company, $permission)) {
            throw new AuthorizationException(__('You are not allowed to do this.'));
        }
    }

    public static function membershipCan(Membership $membership, ZatcaRegulatoryPermission $permission): bool
    {
        $granted = in_array($permission->value, (array) ($membership->zatca_permissions ?? []), true);

        return match ($membership->role) {
            CompanyRole::Owner => true,
            CompanyRole::Admin => $permission !== ZatcaRegulatoryPermission::Manage || $granted,
            CompanyRole::Accountant => $permission === ZatcaRegulatoryPermission::View
                || ($permission === ZatcaRegulatoryPermission::Evidence && $granted),
            CompanyRole::Custom => $permission === ZatcaRegulatoryPermission::View && $granted,
            default => false,
        };
    }

    /**
     * Permissions an Owner may grant to a member of this role.
     *
     * @return list<ZatcaRegulatoryPermission>
     */
    public static function grantableTo(CompanyRole $role): array
    {
        return match ($role) {
            CompanyRole::Admin => [ZatcaRegulatoryPermission::Manage],
            CompanyRole::Accountant => [ZatcaRegulatoryPermission::Evidence],
            CompanyRole::Custom => [ZatcaRegulatoryPermission::View],
            default => [],
        };
    }

    /**
     * How many current members other than this user hold the manage
     * permission. Any failure propagates: an error is never "nobody else".
     */
    public function otherManagers(Company $company, User $user): int
    {
        return Membership::query()
            ->where('company_id', $company->id)
            ->where('user_id', '!=', $user->id)
            ->get()
            ->filter(fn (Membership $m): bool => self::membershipCan($m, ZatcaRegulatoryPermission::Manage))
            ->count();
    }

    /**
     * @return list<int>
     */
    public static function ownerIds(Company $company): array
    {
        return Membership::query()
            ->where('company_id', $company->id)
            ->where('role', CompanyRole::Owner->value)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function setGrant(Company $company, User $owner, Membership $target, ZatcaRegulatoryPermission $permission, bool $grant): void
    {
        if ($owner->companyRole($company) !== CompanyRole::Owner || $company->trashed()) {
            throw new AuthorizationException(__('Only the organization owner can change regulatory permissions.'));
        }

        if ((int) $target->company_id !== (int) $company->id || (int) $target->user_id === (int) $owner->id) {
            throw new AuthorizationException(__('You are not allowed to do this.'));
        }

        if (! in_array($permission, self::grantableTo($target->role), true)) {
            throw new AuthorizationException(__('This permission cannot be granted to this role.'));
        }

        DB::transaction(function () use ($company, $target, $permission, $grant): void {
            $locked = Membership::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            $current = array_values(array_filter((array) ($locked->zatca_permissions ?? []), 'is_string'));
            $has = in_array($permission->value, $current, true);

            if ($has === $grant) {
                return;
            }

            $next = $grant
                ? [...$current, $permission->value]
                : array_values(array_diff($current, [$permission->value]));

            $locked->forceFill(['zatca_permissions' => $next === [] ? null : $next])->save();

            app(AccountingAuditRecorder::class)->record(
                (int) $company->id,
                $grant ? AuditAction::ZatcaRegulatoryPermissionGranted : AuditAction::ZatcaRegulatoryPermissionRevoked,
                $locked,
                [
                    'member_user_id' => (int) $locked->user_id,
                    'member_role' => $locked->role->value,
                    'permission' => $permission->value,
                ],
            );

            $target->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
