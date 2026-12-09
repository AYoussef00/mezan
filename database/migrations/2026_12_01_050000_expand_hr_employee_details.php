<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employee_profiles', function (Blueprint $table) {
            $table->string('work_email')->nullable()->after('notes');
            $table->string('personal_email')->nullable()->after('work_email');
            $table->string('mobile_phone', 50)->nullable()->after('personal_email');
            $table->string('work_phone', 50)->nullable()->after('mobile_phone');
            $table->string('emergency_contact_name')->nullable()->after('work_phone');
            $table->string('emergency_contact_phone', 50)->nullable()->after('emergency_contact_name');
            $table->string('national_id', 64)->nullable()->after('emergency_contact_phone');
            $table->date('date_of_birth')->nullable()->after('national_id');
        });

        Schema::create('hr_employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_profile_id')->constrained('hr_employee_profiles')->cascadeOnDelete();
            $table->string('title');
            $table->string('category', 64)->nullable();
            $table->string('original_name');
            $table->string('path');
            $table->string('disk', 32)->default('local');
            $table->string('mime', 127)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_profile_id', 'category']);
        });

        Schema::table('hr_attendance_records', function (Blueprint $table) {
            $table->unsignedInteger('late_minutes')->default(0)->after('status');
            $table->unsignedInteger('early_leave_minutes')->default(0)->after('late_minutes');
            $table->decimal('worked_hours', 5, 2)->nullable()->after('early_leave_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('hr_attendance_records', function (Blueprint $table) {
            $table->dropColumn(['late_minutes', 'early_leave_minutes', 'worked_hours']);
        });

        Schema::dropIfExists('hr_employee_documents');

        Schema::table('hr_employee_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'work_email',
                'personal_email',
                'mobile_phone',
                'work_phone',
                'emergency_contact_name',
                'emergency_contact_phone',
                'national_id',
                'date_of_birth',
            ]);
        });
    }
};
