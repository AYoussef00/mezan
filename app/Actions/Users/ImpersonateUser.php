<?php

namespace App\Actions\Users;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Auth\Impersonation;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Site-admin-only login-as-user. Swaps the web guard to the target while
 * remembering the admin in the session so the session can be restored.
 */
class ImpersonateUser
{
    public function __construct(
        private readonly SecurityLogRecorder $recorder,
    ) {}

    /**
     * @throws HttpException
     */
    public function start(User $actor, User $target, ?Company $withinCompany = null, ?Company $returnCompany = null): void
    {
        abort_unless($actor->site_admin === true, 403);
        abort_if(Impersonation::isActive(), 403);
        abort_if($actor->is($target), 403);
        abort_if($target->site_admin, 403);
        abort_if($target->isDisabled(), 403);

        if ($withinCompany !== null) {
            abort_unless($target->belongsToCompany($withinCompany), 404);
        }

        Impersonation::remember($actor, ($returnCompany ?? $withinCompany)?->id);

        Auth::guard('web')->login($target);
        session()->regenerate();

        if ($withinCompany !== null) {
            $target->switchCompany($withinCompany);
        } elseif ($target->currentCompany === null) {
            $first = $target->companies()->orderBy('name')->first();
            if ($first !== null) {
                $target->switchCompany($first);
            }
        }

        $this->recorder->record(SecurityEvent::UserImpersonationStarted, $target, metadata: [
            'actor' => $actor->email,
            'actor_id' => $actor->id,
            'company_id' => $withinCompany?->id,
        ]);
    }

    /**
     * Restore the original site admin. Returns the restored admin.
     *
     * @throws HttpException
     */
    public function stop(): User
    {
        abort_unless(Impersonation::isActive(), 403);

        $actor = Impersonation::actor();
        abort_unless($actor !== null && $actor->site_admin === true && ! $actor->isDisabled(), 403);

        $subject = Auth::guard('web')->user();

        Impersonation::forget();
        Auth::guard('web')->login($actor);
        session()->regenerate();

        $this->recorder->record(SecurityEvent::UserImpersonationStopped, $actor, metadata: [
            'subject' => $subject instanceof User ? $subject->email : null,
            'subject_id' => $subject instanceof User ? $subject->id : null,
        ]);

        return $actor;
    }
}
