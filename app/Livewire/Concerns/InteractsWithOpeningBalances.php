<?php

namespace App\Livewire\Concerns;

use App\Models\OpeningBalanceState;
use Closure;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use RuntimeException;

/**
 * Shared owner-only workspace. Draft edits never post to the ledger.
 * The host component must expose `public Company $company` and call
 * {@see resolveObState()} in mount().
 */
trait InteractsWithOpeningBalances
{
    public OpeningBalanceState $obState;

    protected function resolveObState(): void
    {
        $this->obState = OpeningBalanceState::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->company->id],
            [
                'as_of_date' => OpeningBalanceState::defaultAsOfDate($this->company)->toDateString(),
                'created_by_user_id' => Auth::id(),
            ],
        );
    }

    public function hydrateInteractsWithOpeningBalances(): void
    {
        abort_unless(auth()->user()?->ownsCompany($this->company)
            && (int) $this->company->id === (int) $this->obState->company_id, 403);
    }

    #[Computed]
    public function obReadOnly(): bool
    {
        return $this->obState->readOnlyReason() !== null;
    }

    protected function editDraft(Closure $operation): bool
    {
        try {
            $this->obState->withDraft($operation);
        } catch (RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return false;
        } finally {
            $this->obState->refresh();
            unset($this->obReadOnly);
        }

        return true;
    }

    protected function obEditable(): bool
    {
        if ($reason = $this->obState->refresh()->readOnlyReason()) {
            Flux::toast(variant: 'danger', text: $reason);

            return false;
        }

        return true;
    }
}
