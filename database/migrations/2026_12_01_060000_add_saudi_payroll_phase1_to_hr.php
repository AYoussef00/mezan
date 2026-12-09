<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employee_profiles', function (Blueprint $table) {
            $table->string('id_document_type', 32)->nullable()->after('national_id');
            $table->date('id_expires_on')->nullable()->after('id_document_type');
            $table->string('passport_number', 64)->nullable()->after('id_expires_on');
            $table->date('passport_expires_on')->nullable()->after('passport_number');
            $table->string('iban', 34)->nullable()->after('passport_expires_on');
            $table->string('bank_name')->nullable()->after('iban');
        });

        Schema::table('hr_contracts', function (Blueprint $table) {
            $table->unsignedBigInteger('housing_allowance_cents')->nullable()->after('salary_cents');
            $table->unsignedBigInteger('transport_allowance_cents')->nullable()->after('housing_allowance_cents');
            $table->unsignedBigInteger('other_allowance_cents')->nullable()->after('transport_allowance_cents');
            $table->date('probation_ends_on')->nullable()->after('ends_on');
        });

        Schema::create('hr_pay_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->date('pay_date');
            $table->string('status', 32)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'period_start', 'period_end']);
        });

        Schema::create('hr_pay_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pay_run_id')->constrained('hr_pay_runs')->cascadeOnDelete();
            $table->foreignId('employee_profile_id')->constrained('hr_employee_profiles')->cascadeOnDelete();
            $table->foreignId('contract_id')->nullable()->constrained('hr_contracts')->nullOnDelete();
            $table->unsignedBigInteger('basic_cents')->default(0);
            $table->unsignedBigInteger('housing_allowance_cents')->default(0);
            $table->unsignedBigInteger('transport_allowance_cents')->default(0);
            $table->unsignedBigInteger('other_allowance_cents')->default(0);
            $table->unsignedBigInteger('gross_cents')->default(0);
            $table->unsignedBigInteger('net_cents')->default(0);
            $table->string('currency', 3)->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->unique(['pay_run_id', 'employee_profile_id']);
            $table->index(['company_id', 'employee_profile_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_pay_run_lines');
        Schema::dropIfExists('hr_pay_runs');

        Schema::table('hr_contracts', function (Blueprint $table) {
            $table->dropColumn([
                'housing_allowance_cents',
                'transport_allowance_cents',
                'other_allowance_cents',
                'probation_ends_on',
            ]);
        });

        Schema::table('hr_employee_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'id_document_type',
                'id_expires_on',
                'passport_number',
                'passport_expires_on',
                'iban',
                'bank_name',
            ]);
        });
    }
};
