<?php

use App\Enums\CompanyRole;
use App\Hr\Actions\SaveAttendanceRecord;
use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Enums\AttendanceStatus;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Support\EmployeeJourney;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['features_hr' => true]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->employee = Contact::create([
        'display_name' => 'Journey Employee',
        'is_employee' => true,
        'is_active' => true,
        'email' => 'journey@example.test',
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('stores detailed HR contact fields on the profile', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-J1',
        'hired_on' => '2025-01-10',
        'work_email' => 'journey@company.test',
        'personal_email' => 'journey.personal@example.test',
        'mobile_phone' => '0551234567',
        'work_phone' => '0112345678',
        'national_id' => '1234567890',
    ]);

    expect($profile->work_email)->toBe('journey@company.test')
        ->and($profile->personal_email)->toBe('journey.personal@example.test')
        ->and($profile->mobile_phone)->toBe('0551234567');
});

it('calculates worked hours and lateness on attendance', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-J2',
    ]);

    $record = app(SaveAttendanceRecord::class)->handle([
        'employee_profile_id' => $profile->id,
        'worked_on' => '2026-03-04',
        'check_in' => '09:30',
        'check_out' => '17:00',
        'status' => AttendanceStatus::Present->value,
    ]);

    expect((float) $record->worked_hours)->toBe(7.5)
        ->and($record->late_minutes)->toBe(30)
        ->and($record->checkInLabel())->toContain('2026-03-04')
        ->and($record->checkInLabel())->toContain('09:30');
});

it('builds an employee journey including hire and attendance', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-J3',
        'hired_on' => '2025-06-01',
    ]);

    app(SaveAttendanceRecord::class)->handle([
        'employee_profile_id' => $profile->id,
        'worked_on' => '2025-06-02',
        'check_in' => '09:00',
        'check_out' => '17:00',
        'status' => AttendanceStatus::Present->value,
    ]);

    $events = EmployeeJourney::for($profile->fresh());

    expect(collect($events)->pluck('kind')->all())->toContain('hire', 'attendance');
});

it('renders the employee journey page', function () {
    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'employee_number' => 'EMP-J4',
        'hired_on' => '2025-01-01',
        'work_email' => 'show@company.test',
        'mobile_phone' => '0559998877',
    ]);

    Livewire::test('pages::hr.employees.show', [
        'company' => $this->company,
        'profile' => $profile,
    ])
        ->assertOk()
        ->assertSee('Journey Employee')
        ->assertSee('show@company.test')
        ->assertSee('0559998877')
        ->assertSee(__('Employee journey'));
});
