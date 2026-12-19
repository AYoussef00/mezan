<?php

namespace App\Services\OpeningBalances\Importers;

use App\Models\Company;
use App\Models\OpeningBalanceState;
use App\Services\Migration\ImportResult;
use Closure;
use RuntimeException;

trait CommitsOpeningDraft
{
    private function commitDraft(Company $company, Closure $commit): ImportResult
    {
        try {
            $state = OpeningBalanceState::for($company);
            if (! $state) {
                throw new RuntimeException('Open the Opening Balances workspace first.');
            }

            return $state->withDraft($commit);
        } catch (RuntimeException $e) {
            return new ImportResult(false, [], [['row' => 0, 'message' => $e->getMessage()]]);
        }
    }
}
