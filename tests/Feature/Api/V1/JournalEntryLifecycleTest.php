<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Posting\JournalPoster;
use Tests\Feature\Journal\JournalSnapshot;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->debitAccount = Account::query()->where('subtype', AccountSubtype::Expense->value)->first();
    $this->creditAccount = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function journalPayload(array $overrides = []): array
{
    return array_merge([
        'entry_date' => '2026-05-20',
        'memo' => 'Test entry',
        'lines' => [
            ['account_id' => test()->debitAccount->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => test()->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ], $overrides);
}

it('lists journal entries with pagination meta', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->assertStatus(201);

    $this->getJson('/api/v1/journal-entries', $this->h)
        ->assertStatus(200)
        ->assertJsonStructure(['data', 'links', 'meta'])
        ->assertJsonPath('meta.total', 1);
});

it('shows a single journal entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->getJson("/api/v1/journal-entries/{$id}", $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.status', 'posted');
});

it('posts by default when storing', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.is_posted', true);
});

it('creates a draft when post is false', function () {
    $response = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h);

    $response->assertStatus(201)->assertJsonPath('data.status', 'draft');
    expect($response->json('data.is_posted'))->toBeFalse();
});

it('auto-generates an entry number when omitted', function () {
    $no = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.entry_no');

    expect($no)->toStartWith('JE-');
});

it('rejects an unbalanced entry with 422', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 4000],
        ],
    ]), $this->h)->assertStatus(422);
});

it('edits a draft via update', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'memo' => 'Updated memo',
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 9900, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 9900],
        ],
    ]), $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.memo', 'Updated memo')
        ->assertJsonPath('data.total_debits_cents', 9900)
        ->assertJsonPath('data.status', 'draft');
});

it('rejects posted journal updates even when the client resets posting evidence', function (string $method) {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $before = JournalSnapshot::capture();

    $this->json($method, "/api/v1/journal-entries/{$id}", journalPayload([
        'entry_no' => 'JE-CHANGED',
        'entry_date' => '2026-05-21',
        'memo' => 'Changed memo',
        'is_posted' => false,
        'posted_at' => null,
        'status' => 'draft',
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 12300],
        ],
    ]), $this->h)->assertConflict();

    expect(JournalSnapshot::capture())->toBe($before);
})->with(['PATCH', 'PUT']);

it('returns a conflict for a status-only PATCH before draft validation', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $before = JournalSnapshot::capture();

    $this->patchJson("/api/v1/journal-entries/{$id}", ['is_posted' => false, 'posted_at' => null], $this->h)
        ->assertConflict();

    expect(JournalSnapshot::capture())->toBe($before);
});

it('rejects editing a source-linked entry with 409', function (bool $post) {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $entry = JournalEntry::query()->findOrFail($id);
    $entry->update(['source_type' => Deposit::class, 'source_id' => 1]);
    if ($post) {
        app(JournalPoster::class)->post($entry);
    }
    $before = JournalSnapshot::capture();

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'memo' => 'should not save',
    ]), $this->h)->assertStatus(409);

    expect(JournalSnapshot::capture())->toBe($before);
})->with(['draft' => false, 'posted' => true]);

it('rejects posted edits before checking the proposed balance', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $before = JournalSnapshot::capture();

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 99],
        ],
    ]), $this->h)->assertConflict();

    expect(JournalSnapshot::capture())->toBe($before);
});

it('preserves the reconciled bank line on a posted edit conflict', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    app()->instance('current_company', $this->company);
    $rec = BankReconciliation::factory()->completed()->create([
        'company_id' => $this->company->id,
        'account_id' => $this->creditAccount->id,
        'statement_date' => '2026-05-31',
    ]);
    claimLinesForReconciliation($rec, JournalEntry::query()->findOrFail($id));
    $before = JournalSnapshot::capture();

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 12300],
        ],
    ]), $this->h)->assertConflict();

    expect(JournalSnapshot::capture())->toBe($before);
});

it('still allows the API to post a new entry dated inside a reconciled period', function () {
    BankReconciliation::factory()->completed()->create([
        'company_id' => $this->company->id,
        'account_id' => $this->creditAccount->id,
        'statement_date' => '2026-05-31',
    ]);

    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'posted');
});

it('posts a draft via the post action', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->postJson("/api/v1/journal-entries/{$id}/post", [], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'posted');

    expect(JournalEntry::withoutGlobalScopes()->find($id)->is_posted)->toBeTrue();
});

it('refuses repeated posting and DELETE without voiding or reversing the original', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $before = JournalSnapshot::capture();

    $this->postJson("/api/v1/journal-entries/{$id}/post", [], $this->h)->assertConflict();
    expect(JournalSnapshot::capture())->toBe($before);

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertConflict();
    expect(JournalSnapshot::capture())->toBe($before);
});

it('preserves both sides of an explicit void when subsequent writes are rejected', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $entry = JournalEntry::query()->findOrFail($id);
    $reversal = app(JournalPoster::class)->void($entry);
    expect($entry->fresh()->reversed_by_entry_id)->toBe($reversal->id)
        ->and($reversal->reverses_entry_id)->toBe($entry->id);
    $before = JournalSnapshot::capture();

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload(['memo' => 'After void']), $this->h)->assertConflict();
    expect(JournalSnapshot::capture())->toBe($before);

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertConflict();
    expect(JournalSnapshot::capture())->toBe($before);
});

it('deletes a draft entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertStatus(204);

    expect(JournalEntry::withoutGlobalScopes()->whereKey($id)->exists())->toBeFalse()
        ->and(JournalLine::withoutGlobalScopes()->where('journal_entry_id', $id)->exists())->toBeFalse();
});

it('refuses to delete a source-linked draft entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');
    JournalEntry::withoutGlobalScopes()->whereKey($id)->update(['source_type' => Deposit::class, 'source_id' => 1]);

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertStatus(422);

    expect(JournalEntry::withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
});

it('returns 404 for another company\'s entry', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');

    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $before = JournalSnapshot::capture();
    $otherHeaders = ['Authorization' => "Bearer {$otherPlain}"];
    $this->getJson("/api/v1/journal-entries/{$id}", $otherHeaders)->assertNotFound();
    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload(), $otherHeaders)->assertNotFound();
    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $otherHeaders)->assertNotFound();

    app()->instance('current_company', $this->company);
    expect(JournalSnapshot::capture())->toBe($before);
});

it('forbids writes with an accounting:read key', function () {
    ['plaintext' => $ro] = CompanyApiKey::mint($this->company, 'RO', null, ['accounting:read']);

    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $before = JournalSnapshot::capture();
    $headers = ['Authorization' => "Bearer {$ro}"];
    $this->getJson('/api/v1/journal-entries', $headers)->assertOk();
    $this->postJson('/api/v1/journal-entries', journalPayload(), $headers)->assertForbidden();
    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload(), $headers)->assertForbidden();
    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $headers)->assertForbidden();

    expect(JournalSnapshot::capture())->toBe($before);
});
