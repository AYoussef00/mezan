<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_year_closes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('fiscal_year_start');
            $table->date('fiscal_year_end');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('reopened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->date('previous_lock_date')->nullable();
            $table->string('previous_lock_mode', 20)->nullable();
            $table->boolean('lock_advanced')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'fiscal_year_start']);
            $table->index(['company_id', 'fiscal_year_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_year_closes');
    }
};
