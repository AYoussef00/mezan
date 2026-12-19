<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\JournalLine;
use App\Services\Posting\DepositPoster;
use Illuminate\Support\Facades\DB;

/**
 * Both modes report the bare "Deposit" a pre-memo poster left on a bank leg.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $deposit = Deposit::create([
        'bank_account_id' => $bank->id,
        'deposit_no' => 'DEP-DRY-1',
        'deposit_date' => now()->toDateString(),
        'memo' => 'August 2026 Interac Deposits',
    ]);
    $deposit->lines()->create([
        'account_id' => $income->id,
        'description' => 'Interac',
        'amount_cents' => 161815,
        'line_order' => 0,
    ]);
    JournalLine::creating(function (JournalLine $line) use ($bank) {
        if ($line->account_id === $bank->id) {
            $line->memo = 'Deposit';
        }
    });
    app(DepositPoster::class)->post($deposit->fresh('lines'));

    $this->lineId = (int) DB::table('journal_lines')
        ->where('journal_entry_id', $deposit->fresh()->journal_entry_id)
        ->where('account_id', $bank->id)
        ->value('id');

    app()->forgetInstance('current_company');
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('counts the unchanged memos in both modes', function () {
    $this->artisan('banking:backfill-line-memos', ['company' => $this->company->slug, '--dry-run' => true])
        ->expectsOutputToContain("Company {$this->company->slug} — left 1 legacy bank line memo(s) unchanged.")
        ->assertSuccessful();

    expect(DB::table('journal_lines')->where('id', $this->lineId)->value('memo'))->toBe('Deposit');

    $this->artisan('banking:backfill-line-memos', ['company' => $this->company->slug])
        ->expectsOutputToContain("Company {$this->company->slug} — left 1 legacy bank line memo(s) unchanged.")
        ->assertSuccessful();

    expect(DB::table('journal_lines')->where('id', $this->lineId)->value('memo'))->toBe('Deposit');
});

it('resolves the company argument by id or by slug, never both', function () {
    // MySQL coerces `id = '<n>st-street-bakery'` to `id = <n>`, so an
    // `id OR slug` lookup would also pull in the company with that id. SQLite
    // does not coerce, so this documents the intent rather than reproducing it.
    $decoy = Company::factory()->create(['slug' => $this->company->id.'st-street-bakery']);

    $this->artisan('banking:backfill-line-memos', ['company' => $decoy->slug, '--dry-run' => true])
        ->expectsOutputToContain("Company {$decoy->slug} — left 0 legacy bank line memo(s) unchanged.")
        ->doesntExpectOutputToContain("Company {$this->company->slug}")
        ->assertSuccessful();

    $this->artisan('banking:backfill-line-memos', ['company' => (string) $this->company->id, '--dry-run' => true])
        ->expectsOutputToContain("Company {$this->company->slug} — left 1 legacy bank line memo(s) unchanged.")
        ->doesntExpectOutputToContain("Company {$decoy->slug}")
        ->assertSuccessful();

    expect(DB::table('journal_lines')->where('id', $this->lineId)->value('memo'))->toBe('Deposit');
});
