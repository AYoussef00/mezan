<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_pay_runs', function (Blueprint $table) {
            $table->foreignId('journal_entry_id')->nullable()->after('notes')->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('payment_journal_entry_id')->nullable()->after('journal_entry_id')->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('bank_account_id')->nullable()->after('payment_journal_entry_id')->constrained('accounts')->nullOnDelete();
            $table->timestamp('posted_at')->nullable()->after('bank_account_id');
            $table->timestamp('paid_at')->nullable()->after('posted_at');
        });

        Schema::table('hr_pay_run_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('employee_gosi_cents')->default(0)->after('gross_cents');
            $table->unsignedBigInteger('employer_gosi_cents')->default(0)->after('employee_gosi_cents');
        });
    }

    public function down(): void
    {
        Schema::table('hr_pay_run_lines', function (Blueprint $table) {
            $table->dropColumn(['employee_gosi_cents', 'employer_gosi_cents']);
        });

        Schema::table('hr_pay_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropConstrainedForeignId('payment_journal_entry_id');
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropColumn(['posted_at', 'paid_at']);
        });
    }
};
