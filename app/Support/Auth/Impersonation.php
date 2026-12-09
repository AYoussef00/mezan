<?php

namespace App\Support\Auth;

use App\Models\User;

/**
 * Session markers for site-admin "login as user" sessions.
 *
 * The acting admin's id is kept in the session while Auth::user() is the
 * impersonated account, so StopImpersonation can restore the original login.
 */
final class Impersonation
{
    public const ACTOR_ID = 'impersonator_user_id';

    public const RETURN_COMPANY_ID = 'impersonation_return_company_id';

    public static function isActive(): bool
    {
        return self::actorId() !== null;
    }

    public static function actorId(): ?int
    {
        $id = session(self::ACTOR_ID);

        return is_numeric($id) ? (int) $id : null;
    }

    public static function actor(): ?User
    {
        $id = self::actorId();

        return $id === null ? null : User::query()->find($id);
    }

    public static function returnCompanyId(): ?int
    {
        $id = session(self::RETURN_COMPANY_ID);

        return is_numeric($id) ? (int) $id : null;
    }

    public static function remember(User $actor, ?int $returnCompanyId = null): void
    {
        session([
            self::ACTOR_ID => $actor->id,
            self::RETURN_COMPANY_ID => $returnCompanyId,
        ]);
    }

    public static function forget(): void
    {
        session()->forget([self::ACTOR_ID, self::RETURN_COMPANY_ID]);
    }
}
