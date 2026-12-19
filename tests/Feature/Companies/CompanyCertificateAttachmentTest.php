<?php

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['name' => 'Certificate Co']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('attaches a certificate as soon as it is uploaded and lists it on the company page', function () {
    $file = UploadedFile::fake()->create('vat-certificate.pdf', 40, 'application/pdf');

    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->set('taxCertificates', [$file])
        ->assertHasNoErrors()
        ->assertSee('vat-certificate.pdf');

    $attachment = Attachment::query()->firstOrFail();

    expect($attachment->attachable_type)->toBe($this->company->getMorphClass())
        ->and($attachment->attachable_id)->toBe($this->company->id)
        ->and($attachment->company_id)->toBe($this->company->id)
        ->and($attachment->original_filename)->toBe('vat-certificate.pdf');

    Storage::disk('local')->assertExists($attachment->path);

    $this->get(route('attachments.download', [
        'company' => $this->company->slug,
        'attachment' => $attachment->id,
    ]).'?inline=1')->assertOk();
});

it('keeps every uploaded certificate on the commercial information section', function () {
    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->set('taxCertificates', [UploadedFile::fake()->create('vat.pdf', 20, 'application/pdf')])
        ->assertHasNoErrors()
        ->set('taxCertificates', [UploadedFile::fake()->image('registry.png', 80, 80)])
        ->assertHasNoErrors()
        ->assertSee('vat.pdf')
        ->assertSee('registry.png');

    expect(Attachment::query()->count())->toBe(2);
});

it('removes a company certificate attachment', function () {
    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->set('taxCertificates', [UploadedFile::fake()->create('old.pdf', 12, 'application/pdf')]);

    $attachment = Attachment::query()->firstOrFail();
    $path = $attachment->path;

    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->call('removeCertificateAttachment', $attachment->id)
        ->assertHasNoErrors()
        ->assertDontSee('old.pdf');

    expect(Attachment::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('lets a settings member download a company certificate and refuses other sections', function () {
    Livewire::test('pages::companies.edit', ['company' => $this->company])
        ->set('taxCertificates', [UploadedFile::fake()->create('vat.pdf', 16, 'application/pdf')]);

    $attachment = Attachment::query()->firstOrFail();
    $settings = customSectionsMember($this->company, [Section::Settings]);
    $customers = customSectionsMember($this->company, [Section::Customers]);

    $this->actingAs($settings)
        ->get(route('attachments.download', ['company' => $this->company->slug, 'attachment' => $attachment->id]))
        ->assertOk();

    $this->actingAs($customers)
        ->get(route('attachments.download', ['company' => $this->company->slug, 'attachment' => $attachment->id]))
        ->assertForbidden();
});
