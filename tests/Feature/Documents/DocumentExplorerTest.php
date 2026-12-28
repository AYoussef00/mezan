<?php

use App\Actions\Documents\SaveDocumentFolder;
use App\Enums\CompanyRole;
use App\Models\Company;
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
        ->assertSeeHtml('data-type="PDF file"')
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
        ->assertDontSeeHtml('data-test="document-edit"')
        ->assertDontSeeHtml('data-test="document-remove"')
        ->assertDontSeeHtml('data-test="folder-actions-menu"');
});
