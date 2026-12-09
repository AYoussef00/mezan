<?php

namespace Database\Seeders;

use App\Hr\Actions\CalculatePayRun;
use App\Hr\Actions\SavePayRun;
use App\Hr\Enums\AttendanceStatus;
use App\Hr\Enums\ContractType;
use App\Hr\Enums\CustodyAssignmentStatus;
use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Hr\Enums\LeaveRequestStatus;
use App\Hr\Models\AttendanceRecord;
use App\Hr\Models\Contract;
use App\Hr\Models\CustodyAssignment;
use App\Hr\Models\CustodyItem;
use App\Hr\Models\Department;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\LeaveBalance;
use App\Hr\Models\LeavePolicy;
use App\Hr\Models\LeaveRequest;
use App\Hr\Models\PayRun;
use App\Hr\Models\PayRunLine;
use App\Hr\Models\Position;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo HR data (departments, profiles, contracts, leave, attendance, custody)
 * for companies that already have employee contacts.
 *
 *   php artisan db:seed --class=HrDemoSeeder
 */
class HrDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('HrDemoSeeder must not run in production.');
        }

        $companies = Company::query()
            ->where('features_hr', true)
            ->orderBy('id')
            ->get();

        if ($companies->isEmpty()) {
            $this->command?->warn('No companies with features_hr=true.');

            return;
        }

        foreach ($companies as $company) {
            $this->seedCompany($company);
        }
    }

    private function seedCompany(Company $company): void
    {
        app()->instance('current_company', $company);

        $employees = Contact::query()
            ->where('is_employee', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($employees->isEmpty()) {
            $this->command?->warn("Skip {$company->slug}: no employees.");

            return;
        }

        DB::transaction(function () use ($company, $employees): void {
            // Idempotent-ish: wipe prior HR demo rows for this company then rebuild.
            PayRunLine::query()->where('company_id', $company->id)->delete();
            PayRun::query()->where('company_id', $company->id)->delete();
            CustodyAssignment::query()->where('company_id', $company->id)->delete();
            CustodyItem::query()->where('company_id', $company->id)->delete();
            AttendanceRecord::query()->where('company_id', $company->id)->delete();
            LeaveRequest::query()->where('company_id', $company->id)->delete();
            LeaveBalance::query()->where('company_id', $company->id)->delete();
            LeavePolicy::query()->where('company_id', $company->id)->delete();
            Contract::query()->where('company_id', $company->id)->delete();
            EmployeeProfile::query()->where('company_id', $company->id)->delete();
            Position::query()->where('company_id', $company->id)->delete();
            Department::query()->where('company_id', $company->id)->delete();

            $departments = $this->departments();
            $positions = $this->positions($departments);
            $profiles = $this->profiles($employees, $departments, $positions);
            $this->contracts($profiles, $company->currency_code ?: 'SAR');
            [$annual, $sick] = $this->leavePolicies();
            $this->leaveBalancesAndRequests($profiles, $annual, $sick);
            $this->attendance($profiles);
            $this->custody($profiles);
            $this->payrollRun();

            $this->command?->info(sprintf(
                'HR demo seeded for %s — %d profiles, %d departments, leave + attendance + custody + pay run.',
                $company->slug,
                $profiles->count(),
                count($departments),
            ));
        });
    }

    /**
     * @return array<string, Department>
     */
    private function departments(): array
    {
        $rows = [
            'ops' => ['name' => 'العمليات', 'code' => 'OPS'],
            'hr' => ['name' => 'الموارد البشرية', 'code' => 'HR'],
            'sales' => ['name' => 'المبيعات وخدمة العملاء', 'code' => 'SAL'],
            'admin' => ['name' => 'الشؤون الإدارية', 'code' => 'ADM'],
            'retail' => ['name' => 'نقاط البيع', 'code' => 'RTL'],
        ];

        $out = [];
        foreach ($rows as $key => $row) {
            $out[$key] = Department::query()->create([
                'name' => $row['name'],
                'code' => $row['code'],
                'is_active' => true,
            ]);
        }

        return $out;
    }

    /**
     * @param  array<string, Department>  $departments
     * @return array<string, Position>
     */
    private function positions(array $departments): array
    {
        $rows = [
            'account_mgr' => ['title' => 'مديرة حسابات العملاء', 'code' => 'ACC-MGR', 'dept' => 'sales'],
            'recruiter' => ['title' => 'منسقة توظيف', 'code' => 'REC', 'dept' => 'hr'],
            'client_rel' => ['title' => 'مسؤولة علاقات عملاء', 'code' => 'CR', 'dept' => 'sales'],
            'cashier' => ['title' => 'كاشيرة نقاط بيع', 'code' => 'CASH', 'dept' => 'retail'],
            'sales_rep' => ['title' => 'مندوبة مبيعات', 'code' => 'SALES', 'dept' => 'sales'],
            'receptionist' => ['title' => 'موظفة استقبال', 'code' => 'RCPT', 'dept' => 'admin'],
            'admin_asst' => ['title' => 'مساعدة إدارية', 'code' => 'ADM-ASST', 'dept' => 'admin'],
            'csr' => ['title' => 'ممثلة خدمة عملاء', 'code' => 'CSR', 'dept' => 'sales'],
            'hotel_rcpt' => ['title' => 'موظفة استقبال فندقي', 'code' => 'HTL', 'dept' => 'ops'],
            'hr_coord' => ['title' => 'منسقة موارد بشرية', 'code' => 'HR-COORD', 'dept' => 'hr'],
        ];

        $out = [];
        foreach ($rows as $key => $row) {
            $out[$key] = Position::query()->create([
                'title' => $row['title'],
                'code' => $row['code'],
                'department_id' => $departments[$row['dept']]->id,
                'is_active' => true,
            ]);
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Contact>  $employees
     * @param  array<string, Department>  $departments
     * @param  array<string, Position>  $positions
     * @return \Illuminate\Support\Collection<int, EmployeeProfile>
     */
    private function profiles($employees, array $departments, array $positions)
    {
        $manager = $employees->first();
        $profiles = collect();

        foreach ($employees as $index => $employee) {
            [$deptKey, $posKey] = $this->mapEmployee($employee);
            $hired = CarbonImmutable::parse('2024-01-15')->addMonths($index % 10);

            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '.', (string) ($employee->employee_id ?: 'emp'.($index + 1))) ?: 'emp');

            $profiles->push(EmployeeProfile::query()->create([
                'contact_id' => $employee->id,
                'department_id' => $departments[$deptKey]->id,
                'position_id' => $positions[$posKey]->id,
                'manager_contact_id' => $manager && $manager->id !== $employee->id ? $manager->id : null,
                'employee_number' => $employee->employee_id ?: ('HR-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT)),
                'employment_status' => EmploymentStatus::Active,
                'work_location' => $index % 3 === 0 ? 'الرياض — المقر' : 'موقع عميل',
                'hired_on' => $hired->toDateString(),
                'notes' => 'بيانات تجريبية لموديول الموارد البشرية',
                'work_email' => $slug.'@basmah.work',
                'personal_email' => $slug.'@gmail.example',
                'mobile_phone' => '05'.str_pad((string) (10000000 + $index * 137), 8, '0', STR_PAD_LEFT),
                'work_phone' => '011'.str_pad((string) (4000000 + $index), 7, '0', STR_PAD_LEFT),
                'emergency_contact_name' => 'طوارئ — '.$employee->display_name,
                'emergency_contact_phone' => '05'.str_pad((string) (20000000 + $index * 91), 8, '0', STR_PAD_LEFT),
                'national_id' => '1'.str_pad((string) (100000000 + $index * 17), 9, '0', STR_PAD_LEFT),
                'id_document_type' => $index % 2 === 0 ? IdDocumentType::NationalId : IdDocumentType::Iqama,
                'id_expires_on' => $hired->addYears(5)->toDateString(),
                'passport_number' => 'P'.str_pad((string) (1000000 + $index * 13), 7, '0', STR_PAD_LEFT),
                'passport_expires_on' => $hired->addYears(4)->toDateString(),
                'iban' => 'SA'.str_pad((string) (1000000000000000000 + $index * 97), 22, '0', STR_PAD_LEFT),
                'bank_name' => $index % 2 === 0 ? 'البنك الأهلي السعودي' : 'مصرف الراجحي',
                'date_of_birth' => $hired->subYears(24 + ($index % 10))->toDateString(),
            ]));
        }

        return $profiles;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function mapEmployee(Contact $employee): array
    {
        $title = (string) ($employee->job_title ?? '');

        return match (true) {
            str_contains($title, 'حسابات') => ['sales', 'account_mgr'],
            str_contains($title, 'توظيف') => ['hr', 'recruiter'],
            str_contains($title, 'علاقات عملاء') => ['sales', 'client_rel'],
            str_contains($title, 'كاشيرة') => ['retail', 'cashier'],
            str_contains($title, 'مندوبة مبيعات غرف'), str_contains($title, 'مندوبة مبيعات') => ['sales', 'sales_rep'],
            str_contains($title, 'استقبال فندقي') => ['ops', 'hotel_rcpt'],
            str_contains($title, 'استقبال') => ['admin', 'receptionist'],
            str_contains($title, 'مساعدة إدارية') => ['admin', 'admin_asst'],
            str_contains($title, 'موارد بشرية') => ['hr', 'hr_coord'],
            str_contains($title, 'خدمة عملاء') => ['sales', 'csr'],
            default => ['ops', 'admin_asst'],
        };
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EmployeeProfile>  $profiles
     */
    private function contracts($profiles, string $currency): void
    {
        foreach ($profiles as $index => $profile) {
            $salary = match ($index % 4) {
                0 => 850_000,
                1 => 650_000,
                2 => 550_000,
                default => 450_000,
            };

            $housing = (int) round($salary * 0.25);
            $transport = (int) round($salary * 0.10);

            Contract::query()->create([
                'employee_profile_id' => $profile->id,
                'contract_type' => $index % 5 === 0 ? ContractType::PartTime : ContractType::FullTime,
                'title' => 'عقد عمل محدد المدة',
                'starts_on' => $profile->hired_on?->toDateString() ?? '2024-01-15',
                'ends_on' => CarbonImmutable::parse($profile->hired_on ?? '2024-01-15')->addYears(2)->toDateString(),
                'probation_ends_on' => CarbonImmutable::parse($profile->hired_on ?? '2024-01-15')->addMonths(3)->toDateString(),
                'salary_cents' => $salary,
                'housing_allowance_cents' => $housing,
                'transport_allowance_cents' => $transport,
                'other_allowance_cents' => $index % 3 === 0 ? 25_000 : 0,
                'currency' => $currency,
                'is_active' => true,
                'notes' => 'عقد تجريبي',
            ]);
        }
    }

    private function payrollRun(): void
    {
        $start = now()->startOfMonth();
        $payRun = app(SavePayRun::class)->handle([
            'period_start' => $start->toDateString(),
            'period_end' => $start->copy()->endOfMonth()->toDateString(),
            'pay_date' => $start->copy()->endOfMonth()->toDateString(),
            'notes' => 'مسير رواتب تجريبي',
        ]);

        app(CalculatePayRun::class)->handle($payRun);
    }

    /**
     * @return array{0: LeavePolicy, 1: LeavePolicy}
     */
    private function leavePolicies(): array
    {
        $annual = LeavePolicy::query()->create([
            'name' => 'إجازة سنوية',
            'code' => 'ANNUAL',
            'annual_days' => 21,
            'is_paid' => true,
            'is_active' => true,
        ]);

        $sick = LeavePolicy::query()->create([
            'name' => 'إجازة مرضية',
            'code' => 'SICK',
            'annual_days' => 10,
            'is_paid' => true,
            'is_active' => true,
        ]);

        LeavePolicy::query()->create([
            'name' => 'إجازة بدون راتب',
            'code' => 'UNPAID',
            'annual_days' => 0,
            'is_paid' => false,
            'is_active' => true,
        ]);

        return [$annual, $sick];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EmployeeProfile>  $profiles
     */
    private function leaveBalancesAndRequests($profiles, LeavePolicy $annual, LeavePolicy $sick): void
    {
        $decider = User::query()->where('site_admin', true)->orderBy('id')->first()
            ?? User::query()->orderBy('id')->first();

        foreach ($profiles as $index => $profile) {
            LeaveBalance::query()->create([
                'employee_profile_id' => $profile->id,
                'leave_policy_id' => $annual->id,
                'balance_days' => 21 - ($index % 5),
            ]);
            LeaveBalance::query()->create([
                'employee_profile_id' => $profile->id,
                'leave_policy_id' => $sick->id,
                'balance_days' => 10,
            ]);
        }

        $sample = $profiles->take(5)->values();
        foreach ($sample as $i => $profile) {
            $start = CarbonImmutable::now()->addDays(7 + ($i * 3));
            $days = $i === 0 ? 3 : 1;
            $status = match ($i) {
                0 => LeaveRequestStatus::Approved,
                1 => LeaveRequestStatus::Pending,
                2 => LeaveRequestStatus::Rejected,
                default => LeaveRequestStatus::Pending,
            };

            $request = LeaveRequest::query()->create([
                'employee_profile_id' => $profile->id,
                'leave_policy_id' => $i === 2 ? $sick->id : $annual->id,
                'starts_on' => $start->toDateString(),
                'ends_on' => $start->addDays($days - 1)->toDateString(),
                'days' => $days,
                'status' => $status,
                'reason' => $i === 2 ? 'مراجعة طبية' : 'إجازة شخصية',
            ]);

            if ($status !== LeaveRequestStatus::Pending && $decider) {
                $request->forceFill([
                    'decided_by' => $decider->id,
                    'decided_at' => now(),
                    'decision_note' => $status === LeaveRequestStatus::Approved ? 'موافق' : 'تعارض مع الجدول',
                ])->save();

                if ($status === LeaveRequestStatus::Approved) {
                    $balance = LeaveBalance::query()
                        ->where('employee_profile_id', $profile->id)
                        ->where('leave_policy_id', $request->leave_policy_id)
                        ->first();
                    if ($balance) {
                        $balance->balance_days = max(0, (float) $balance->balance_days - $days);
                        $balance->save();
                    }
                }
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EmployeeProfile>  $profiles
     */
    private function attendance($profiles): void
    {
        $today = CarbonImmutable::now()->startOfDay();
        $expectedIn = '09:00';

        foreach ($profiles->take(12) as $index => $profile) {
            for ($d = 0; $d < 5; $d++) {
                $day = $today->subDays($d);
                if ($day->isWeekend()) {
                    continue;
                }

                $late = $index % 3 === 0 && $d === 0;
                $checkIn = $late ? '09:30' : ($index % 4 === 0 ? '08:45' : '09:00');
                $checkOut = $late ? '17:00' : ($index % 4 === 0 ? '17:15' : '17:00');

                $in = CarbonImmutable::parse($day->toDateString().' '.$checkIn);
                $out = CarbonImmutable::parse($day->toDateString().' '.$checkOut);
                $expected = CarbonImmutable::parse($day->toDateString().' '.$expectedIn);
                $expectedOut = $expected->addHours(8);

                $lateMinutes = $in->gt($expected) ? (int) $expected->diffInMinutes($in) : 0;
                $earlyLeave = $out->lt($expectedOut) ? (int) $out->diffInMinutes($expectedOut) : 0;
                $workedHours = round($in->diffInMinutes($out) / 60, 2);

                AttendanceRecord::query()->create([
                    'employee_profile_id' => $profile->id,
                    'worked_on' => $day->toDateString(),
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'status' => $d === 1 && $index % 7 === 0
                        ? AttendanceStatus::Remote
                        : AttendanceStatus::Present,
                    'late_minutes' => $lateMinutes,
                    'early_leave_minutes' => $earlyLeave,
                    'worked_hours' => $workedHours,
                    'notes' => $late ? 'تأخير صباحي' : null,
                ]);
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EmployeeProfile>  $profiles
     */
    private function custody($profiles): void
    {
        $items = [
            ['name' => 'جهاز لابتوب Dell Latitude', 'tag' => 'IT-LTP-01', 'serial_number' => 'DL-88421', 'category' => 'أجهزة'],
            ['name' => 'جهاز لابتوب HP EliteBook', 'tag' => 'IT-LTP-02', 'serial_number' => 'HP-55210', 'category' => 'أجهزة'],
            ['name' => 'جوال عمل iPhone', 'tag' => 'IT-PHN-01', 'serial_number' => 'IP-33190', 'category' => 'أجهزة'],
            ['name' => 'بطاقة دخول المكتب', 'tag' => 'ACS-01', 'serial_number' => null, 'category' => 'صلاحيات'],
            ['name' => 'بطاقة دخول المكتب', 'tag' => 'ACS-02', 'serial_number' => null, 'category' => 'صلاحيات'],
            ['name' => 'سيارة عهدة تويوتا كامري', 'tag' => 'VH-01', 'serial_number' => 'KSA-1234', 'category' => 'مركبات'],
            ['name' => 'جهاز نقطة بيع', 'tag' => 'POS-01', 'serial_number' => 'POS-7781', 'category' => 'أجهزة'],
            ['name' => 'زي عمل — طقم كامل', 'tag' => 'UNI-01', 'serial_number' => null, 'category' => 'مستلزمات'],
        ];

        $created = [];
        foreach ($items as $row) {
            $created[] = CustodyItem::query()->create([
                ...$row,
                'is_active' => true,
                'notes' => 'عهدة تجريبية',
            ]);
        }

        $assignees = $profiles->take(count($created))->values();
        foreach ($created as $i => $item) {
            $profile = $assignees[$i] ?? $profiles->first();
            if ($profile === null) {
                continue;
            }

            $assignedOn = CarbonImmutable::now()->subDays(20 + $i)->toDateString();
            $returned = $i === 7;

            CustodyAssignment::query()->create([
                'custody_item_id' => $item->id,
                'employee_profile_id' => $profile->id,
                'assigned_on' => $assignedOn,
                'returned_on' => $returned ? CarbonImmutable::now()->subDay()->toDateString() : null,
                'status' => $returned ? CustodyAssignmentStatus::Returned : CustodyAssignmentStatus::Assigned,
                'acknowledgment' => 'تم الاستلام بحالة جيدة',
                'notes' => $returned ? 'تم الإرجاع بعد انتهاء المهمة' : null,
            ]);
        }
    }
}
