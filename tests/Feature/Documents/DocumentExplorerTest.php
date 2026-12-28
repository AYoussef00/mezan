<?php

use App\Actions\Documents\SaveDocumentFolder;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\DocumentFolder;
use App\Models\User;
use App\Support\Documents\FolderTree;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->company->members()->attach($this->member, ['role' => CompanyRole::Accountant->value]);

    app()->instance('current_company', $this->company);

    $this->ownerMembership = $this->owner->companyMembership($this->company);
    $this->memberMembership = $this->member->companyMembership($this->company);

    $save = app(SaveDocumentFolder::class);
    $this->legal = $save->handle(['name' => 'Legal'], null, $this->ownerMembership);
    $this->contracts = $save->handle(['name' => 'Contracts', 'parent_folder_id' => $this->legal->id], null, $this->ownerMembership);
    $this->private = $save->handle(['name' => 'Payroll secrets'], null, $this->ownerMembership);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('nests the navigation tree and limits it to folders the member may open', function () {
    app(SaveDocumentFolder::class)->handle(
        ['name' => 'Legal', 'viewer_member_ids' => [$this->memberMembership->id]],
        $this->legal,
        $this->ownerMembership,
    );

    $owner = FolderTree::visibleTo($this->ownerMembership);
    $member = FolderTree::visibleTo($this->memberMembership);

    expect(array_column($owner, 'name'))->toBe(['Legal', 'Payroll secrets'])
        ->and(array_column($owner[0]['children'], 'name'))->toBe(['Contracts'])
        ->and(array_column($member, 'name'))->toBe(['Legal'])
        ->and($member[0]['children'])->toBe([]);
});

it('lists subfolders and files with their details', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::documents.show', ['company' => $this->company, 'folder' => $this->legal])
        ->set('newFiles', [UploadedFile::fake()->create('lease.pdf', 30, 'application/pdf')])
        ->call('uploadFiles')
        ->assertSeeHtml('data-test="subfolder-card"')
        ->assertSeeHtml('data-name="lease.pdf"')
        ->assertSeeHtml('data-group="pdf"')
        ->assertSeeHtml('data-test="document-upload"');
});

it('offers a viewer no upload, rename or delete controls', function () {
    app(SaveDocumentFolder::class)->handle(
        ['name' => 'Legal', 'viewer_member_ids' => [$this->memberMembership->id]],
        $this->legal,
        $this->ownerMembership,
    );
    $this->actingAs($this->member);

    Livewire::test('pages::documents.show', ['company' => $this->company, 'folder' => $this->legal])
        ->assertSee('Legal')
        ->assertDontSee('Payroll secrets')
        ->assertDontSeeHtml('data-test="document-upload"')
        ->assertDontSeeHtml('data-test="document-input"')
        ->assertDontSeeHtml('data-manage="1"')
        ->assertDontSeeHtml('data-test="folder-actions-menu"');
});

it('renames, shares and deletes a folder from the list it appears in', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::documents.index', ['company' => $this->company])
        ->call('openRenameModal', $this->legal->id)
        ->assertSet('renameName', 'Legal')
        ->set('renameName', 'Legal 2026')
        ->call('rename')
        ->assertHasNoErrors()
        ->assertSee('Legal 2026')
        ->call('openShareModal', $this->legal->id)
        ->set('shareMemberIds', [$this->memberMembership->id])
        ->call('saveSharing')
        ->call('deleteListedFolder', $this->private->id)
        ->assertNoRedirect()
        ->assertDontSee('Payroll secrets');

    expect($this->legal->fresh()->name)->toBe('Legal 2026')
        ->and($this->legal->fresh()->viewer_member_ids)->toBe([$this->memberMembership->id])
        ->and($this->private->fresh()->trashed())->toBeTrue();
});

it('keeps acting on the listed subfolder, not the folder being shown', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::documents.show', ['company' => $this->company, 'folder' => $this->legal])
        ->call('openRenameModal', $this->contracts->id)
        ->set('renameName', 'Signed contracts')
        ->call('rename')
        ->call('openRenameModal')
        ->assertSet('renameName', 'Legal');

    expect($this->contracts->fresh()->name)->toBe('Signed contracts')
        ->and($this->contracts->fresh()->parent_folder_id)->toBe($this->legal->id)
        ->and($this->legal->fresh()->name)->toBe('Legal');
});

it('refuses folder actions to a member who can only view', function (string $method) {
    app(SaveDocumentFolder::class)->handle(
        ['name' => 'Legal', 'viewer_member_ids' => [$this->memberMembership->id]],
        $this->legal,
        $this->ownerMembership,
    );
    $this->actingAs($this->member);

    Livewire::test('pages::documents.index', ['company' => $this->company])
        ->call($method, $this->legal->id)
        ->assertForbidden();

    expect($this->legal->fresh()->trashed())->toBeFalse();
})->with(['openRenameModal', 'openShareModal', 'deleteListedFolder']);

it('cannot reach a folder of another company by id', function () {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $foreign = DocumentFolder::create(['name' => 'Foreign', 'company_id' => $other->id]);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->owner);

    Livewire::test('pages::documents.index', ['company' => $this->company])
        ->call('deleteListedFolder', $foreign->id)
        ->assertNotFound();
});

it('names the file in an upload error and reports success only when saved', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::documents.show', ['company' => $this->company, 'folder' => $this->legal])
        ->set('newFiles', [UploadedFile::fake()->create('huge.pdf', 11 * 1024, 'application/pdf')])
        ->call('uploadFiles')
        ->assertHasErrors(['newFiles.0'])
        ->assertSee('The huge.pdf field')
        ->set('newFiles', []) // The test helper appends; the page replaces the batch.
        ->set('newFiles', [UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf')])
        ->call('uploadFiles')
        ->assertReturned(true);
});
