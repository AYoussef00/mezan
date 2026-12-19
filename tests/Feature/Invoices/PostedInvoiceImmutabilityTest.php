<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Models\Company;
use App\Services\Posting\InvoicePoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Accounting\PostedLedger;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->actingAs(editLockMember($this->company, CompanyRole::Owner));
    $this->draft = editLockDraftInvoice($this->company)->fresh('lines');
    $this->poster = app(InvoicePoster::class);
    $this->params = ['company' => $this->company->slug, 'invoice' => $this->draft->id];
    $this->changes = [
        'contact_id' => $this->draft->contact_id,
        'invoice_date' => '2026-06-02',
        'invoice_no' => 'RENUMBERED',
        'memo' => 'Repriced',
        'lines' => [[
            'account_id' => $this->draft->lines->sole()->account_id,
            'quantity' => '2',
            'unit_price_cents' => 7500,
        ]],
    ];
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts the persisted draft edit once even when the poster receives an older loaded copy', function () {
    app(SaveInvoice::class)->handle($this->changes, $this->draft->fresh());
    expect($this->draft->fresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($this->draft->fresh()->journal_entry_id)->toBeNull();

    $entry = $this->poster->post($this->draft);
    expect($entry->lines->sum('debit_cents'))->toBe(15000)
        ->and($entry->lines->sum('credit_cents'))->toBe(15000)
        ->and($entry->memo)->toContain('RENUMBERED')
        ->and($this->draft->fresh()->journal_entry_id)->toBe($entry->id);
});

it('locks a stale draft against save, posting twice, repost and deletion', function () {
    $staleDelete = $this->draft->fresh();
    $staleUpdate = $this->draft->fresh();
    $this->poster->post($this->draft->fresh());
    expect($this->draft->status)->toBe(InvoiceStatus::Draft)
        ->and($this->draft->fresh()->status)->toBe(InvoiceStatus::Posted);

    $reports = function () {
        $calculator = app(ReportCalculator::class);
        $end = CarbonImmutable::parse('2026-06-30');
        $ledger = $calculator->generalLedgerAllAccounts($end->startOfMonth(), $end);
        $ledger['entries'] = $ledger['entries']->all();

        return [$ledger, $calculator->trialBalance($this->company, $end)->pluck('balance', 'account.id')->all()];
    };
    $original = $reports();
    expect($original[0]['entry_count'])->toBe(1)
        ->and($original[0]['total_debit'])->toBe(10000)
        ->and($original[0]['total_credit'])->toBe(10000)
        ->and($original[1])->toHaveCount(2);

    PostedLedger::assertLocked(fn () => $staleUpdate->update(['memo' => 'Stale header']));
    PostedLedger::assertLocked(fn () => app(SaveInvoice::class)->handle($this->changes, $this->draft));
    PostedLedger::assertLocked(fn () => $this->poster->post($this->draft));
    PostedLedger::assertLocked(fn () => $this->poster->repost($this->draft));
    $before = PostedLedger::snapshot();
    expect(fn () => $staleDelete->delete())->toThrow(PostedDocumentDeletionException::class);
    expect(PostedLedger::snapshot())->toBe($before)
        ->and($reports())->toBe($original);
});

it('does not accept forged draft state or edits after an explicit reversal', function () {
    $entry = $this->poster->post($this->draft);
    $invoice = $this->draft->fresh();
    $invoice->forceFill(['status' => InvoiceStatus::Draft, 'posted_at' => null, 'journal_entry_id' => null]);
    PostedLedger::assertLocked(fn () => app(SaveInvoice::class)->handle($this->changes, $invoice));
    PostedLedger::assertLocked(fn () => $invoice->fresh()->forceFill([
        'status' => InvoiceStatus::Draft, 'posted_at' => null, 'journal_entry_id' => null,
    ])->save());
    PostedLedger::assertLocked(fn () => $invoice->lines()->sole()->update(['quantity' => 12]));

    $this->poster->void($invoice->fresh());
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Void)
        ->and($entry->fresh()->reversedBy->reverses_entry_id)->toBe($entry->id);
    PostedLedger::assertLocked(fn () => app(SaveInvoice::class)->handle($this->changes, $invoice->fresh()));
    PostedLedger::assertLocked(fn () => $this->poster->post($invoice->fresh()));
});

it('checks the persisted parent when creating, moving or removing invoice lines', function () {
    $other = editLockDraftInvoice($this->company);
    $line = $this->draft->lines->sole();
    $this->poster->post($this->draft->fresh());
    PostedLedger::assertLocked(fn () => $this->draft->lines()->create($this->changes['lines'][0]));
    PostedLedger::assertLocked(fn () => $line->fresh()->forceFill(['invoice_id' => $other->id])->save());
    PostedLedger::assertLocked(fn () => $other->lines()->sole()->forceFill(['invoice_id' => $this->draft->id])->save());
    PostedLedger::assertLocked(fn () => $line->delete());
});

it('redirects the owner from posted edit to read-only detail', function () {
    $this->poster->post($this->draft);
    $edit = route('invoices.edit', $this->params);
    $show = route('invoices.show', $this->params);
    $this->get($edit)->assertRedirect($show);
    $this->get($show)->assertOk()->assertSee($this->draft->invoice_no)->assertDontSee($edit, false);
});

it('lets the owner edit and post a draft through the invoice form exactly once', function () {
    $this->get(route('invoices.edit', $this->params))->assertOk();
    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $this->draft])
        ->set('memo', 'Approved price')
        ->set('lines.0.unit_price', '170.00')
        ->call('postInvoice')
        ->assertHasNoErrors()
        ->assertRedirect(route('invoices.show', $this->params));

    $invoice = $this->draft->fresh();
    expect($invoice->status)->toBe(InvoiceStatus::Posted)
        ->and($invoice->memo)->toBe('Approved price')
        ->and($invoice->lines->sole()->unit_price_cents)->toBe(17000)
        ->and($invoice->journalEntry->totalDebitsCents())->toBe(17000)
        ->and($invoice->journalEntry->totalCreditsCents())->toBe(17000);
    PostedLedger::assertLocked(fn () => $this->poster->post($invoice));
});

it('rejects a direct Livewire submission after another request posted the draft', function (string $method) {
    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $this->draft])
        ->set('memo', 'Stale form')
        ->set('lines.0.unit_price', '170.00');
    $this->poster->post($this->draft->fresh());
    $before = PostedLedger::snapshot();
    $form->call($method)->assertHasErrors('lines');
    expect(PostedLedger::snapshot())->toBe($before);
})->with(['saveDraft', 'postInvoice']);

it('protects the stored invoice and both ends of line moves even without model events', function (string $write) {
    $other = editLockDraftInvoice($this->company);
    $this->poster->post($this->draft);
    $invoice = $this->draft->fresh();
    $row = DB::table('invoices')->where('id', $invoice->id);
    $line = DB::table('invoice_lines')->where('invoice_id', $invoice->id);
    $before = PostedLedger::snapshot();
    expect(fn () => match ($write) {
        'renumber' => $row->update(['invoice_no' => 'REPLACED']),
        'redate' => $row->update(['invoice_date' => '2026-06-02']),
        'total' => $row->update(['total_cents' => 1]),
        'clear evidence' => $row->update(['status' => 'draft', 'journal_entry_id' => null, 'posted_at' => null]),
        'soft delete' => $row->update(['deleted_at' => now()]),
        'hard delete' => $row->delete(),
        'bulk update' => $invoice->lines()->update(['unit_price_cents' => 1]),
        'bulk delete' => $invoice->lines()->delete(),
        'insert' => DB::table('invoice_lines')->insert([
            'invoice_id' => $invoice->id, 'account_id' => $invoice->lines->sole()->account_id, 'line_order' => 1,
        ]),
        'move out' => $line->update(['invoice_id' => $other->id]),
        'move in' => $other->lines()->update(['invoice_id' => $invoice->id]),
    })->toThrow(QueryException::class);
    expect(PostedLedger::snapshot())->toBe($before);
})->with(['renumber', 'redate', 'total', 'clear evidence', 'soft delete', 'hard delete', 'bulk update', 'bulk delete', 'insert', 'move out', 'move in']);
