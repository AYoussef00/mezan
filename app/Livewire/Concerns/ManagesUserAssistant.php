<?php

namespace App\Livewire\Concerns;

use App\Enums\SecurityEvent;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Assistant\OrganizationSetup;
use App\Support\Assistant\SetupCertificates;
use Flux\Flux;
use Illuminate\Support\Facades\DB;

trait ManagesUserAssistant
{
    abstract protected function assistantTarget(int $userId): User;

    public function toggleAssistant(int $userId): void
    {
        $this->changeAssistant($userId, false);
    }

    public function resetAssistant(int $userId): void
    {
        $this->changeAssistant($userId, true);
    }

    private function changeAssistant(int $userId, bool $reset): void
    {
        abort_unless(auth()->user()?->can('access-platform-owner'), 403);

        $user = DB::transaction(function () use ($userId, $reset) {
            $target = $this->assistantTarget($userId);
            $user = User::query()->lockForUpdate()->findOrFail($target->id);

            if ($reset) {
                // Invalidate chat history in every session without touching the user's books or access.
                app(SetupCertificates::class)->discardFromState($user->assistant_setup);
                $user->assistant_generation++;
                $user->assistant_setup = OrganizationSetup::start($user->companies()->doesntExist());
            } else {
                $user->assistant_enabled = ! $user->assistant_enabled;
            }
            $user->save();

            app(SecurityLogRecorder::class)->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
                'action' => $reset ? 'assistant_reset' : 'assistant_toggled',
                'actor' => auth()->id(),
                'enabled' => $user->assistant_enabled,
            ]);

            return $user;
        });

        unset($this->users);
        Flux::toast(variant: 'success', text: match (true) {
            $reset => trans('assistant.reset_done', ['name' => $user->name]),
            $user->assistant_enabled => __('Chat is on for :name.', ['name' => $user->name]),
            default => __('Chat is off for :name.', ['name' => $user->name]),
        });
    }
}
