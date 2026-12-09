<?php

use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Hr\Actions\AssignCustody;
use App\Hr\Actions\DecideLeaveRequest;
use App\Hr\Actions\ReturnCustody;
use App\Hr\Actions\SaveAttendanceRecord;
use App\Hr\Actions\SaveContract;
use App\Hr\Actions\SaveCustodyItem;
use App\Hr\Actions\SaveDepartment;
use App\Hr\Actions\SaveEmployeeProfile;
use App\Hr\Actions\SaveLeavePolicy;
use App\Hr\Actions\SaveLeaveRequest;
use App\Hr\Actions\SavePosition;
use App\Hr\Enums\AttendanceStatus;
use App\Hr\Enums\ContractType;
use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\LeaveBalance;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['features_hr' => true]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->employee = Contact::create([
        'display_name' => 'Sara Employee',
        'is_employee' => true,
        'is_active' => true,
        'email' => 'sara@example.test',
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('runs hire → contract → leave → attendance → custody end to end', function () {
    $department = app(SaveDepartment::class)->handle([
        'name' => 'Operations',
        'code' => 'OPS',
    ]);

    $position = app(SavePosition::class)->handle([
        'title' => 'Coordinator',
        'department_id' => $department->id,
        'code' => 'COORD',
    ]);

    $profile = app(SaveEmployeeProfile::class)->handle([
        'contact_id' => $this->employee->id,
        'department_id' => $department->id,
        'position_id' => $position->id,
        'employee_number' => 'EMP-100',
        'employment_status' => EmploymentStatus::Active->value,
        'hired_on' => '2026-01-01',
    ]);

    expect($profile->employee_number)->toBe('EMP-100')
        ->and($profile->department_id)->toBe($department->id);

    $contract = app(SaveContract::class)->handle([
        'employee_profile_id' => $profile->id,
        'contract_type' => ContractType::FullTime->value,
        'title' => 'Employment agreement',
        'starts_on' => '2026-01-01',
        'salary_cents' => 1_200_000,
        'currency' => 'SAR',
    ]);

    expect($contract->is_active)->toBeTrue();

    $policy = app(SaveLeavePolicy::class)->handle([
        'name' => 'Annual leave',
        'code' => 'ANNUAL',
        'annual_days' => 21,
    ]);

    LeaveBalance::query()->create([
        'company_id' => $this->company->id,
        'employee_profile_id' => $profile->id,
        'leave_policy_id' => $policy->id,
        'balance_days' => 21,
    ]);

    $leave = app(SaveLeaveRequest::class)->handle([
        'employee_profile_id' => $profile->id,
        'leave_policy_id' => $policy->id,
        'starts_on' => '2026-03-01',
        'ends_on' => '2026-03-03',
        'reason' => 'Family',
    ]);

    expect($leave->status)->toBe(LeaveRequestStatus::Pending)
        ->and((float) $leave->days)->toBe(3.0);

    $approved = app(DecideLeaveRequest::class)->approve($leave, $this->user);

    expect($approved->status)->toBe(LeaveRequestStatus::Approved)
        ->and((float) LeaveBalance::query()->where('employee_profile_id', $profile->id)->value('balance_days'))
        ->toBe(18.0);

    $attendance = app(SaveAttendanceRecord::class)->handle([
        'employee_profile_id' => $profile->id,
        'worked_on' => '2026-03-04',
        'check_in' => '09:00',
        'check_out' => '17:00',
        'status' => AttendanceStatus::Present->value,
    ]);

    expect($attendance->status)->toBe(AttendanceStatus::Present);

    $item = app(SaveCustodyItem::class)->handle([
        'name' => 'Laptop',
        'tag' => 'IT-01',
        'serial_number' => 'SN-9',
        'category' => 'IT',
    ]);

    $assignment = app(AssignCustody::class)->handle([
        'custody_item_id' => $item->id,
        'employee_profile_id' => $profile->id,
        'assigned_on' => '2026-03-04',
        'acknowledgment' => 'Received in good condition',
    ]);

    expect($assignment->status)->toBe(CustodyAssignmentStatus::Assigned);

    $returned = app(ReturnCustody::class)->handle($assignment);

    expect($returned->status)->toBe(CustodyAssignmentStatus::Returned)
        ->and($returned->returned_on)->not->toBeNull();
});

it('exposes HR section in the section enum for owners', function () {
    expect(collect(CompanyRole::Owner->sections())->contains(Section::Hr))->toBeTrue()
        ->and(Section::forRouteName('hr.employees.index'))->toBe([Section::Hr]);
});
