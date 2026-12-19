<?php

namespace App\Actions\Users;

use App\Enums\SecurityEvent;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Security\AccessRevoker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remove a platform login. Memberships go with the user; organizations stay.
 *
 * Two user columns still restrict deletion, so they are cleared first:
 * bank reconciliations keep the completed row and drop the closer, and
 * company restore requests are reassigned to the acting admin.
 */
class DeletePlatformUser
{
    public function __construct(
        private readonly AccessRevoker $revoker,
        private readonly SecurityLogRecorder $recorder,
    ) {}

    public function handle(User $actor, User $target): void
    {
        abort_unless($actor->site_admin === true, 404);
        abort_if($actor->is($target), 403);

        if ($target->site_admin && ! $target->isDisabled()) {
            $usableAdmins = User::query()
                ->where('site_admin', true)
                ->whereNull('disabled_at')
                ->count();

            abort_if($usableAdmins <= 1, 403);
        }

        DB::transaction(function () use ($actor, $target) {
            $this->revoker->revokeForAccountDisabled($target);

            if (Schema::hasTable('bank_reconciliations')) {
                DB::table('bank_reconciliations')
                    ->where('completed_by_user_id', $target->id)
                    ->update(['completed_by_user_id' => null]);
            }

            if (Schema::hasTable('company_restores')) {
                DB::table('company_restores')
                    ->where('requested_by_user_id', $target->id)
                    ->update(['requested_by_user_id' => $actor->id]);
            }

            $this->recorder->record(SecurityEvent::UserUpdatedByAdmin, $target, metadata: [
                'action' => 'deleted',
                'actor' => $actor->email,
                'deleted_user_id' => $target->id,
                'deleted_email' => $target->email,
                'via' => 'company_users_page',
            ]);

            $target->delete();
        });
    }
}
