<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_custody_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('tag', 64)->nullable();
            $table->string('serial_number')->nullable();
            $table->string('category')->nullable();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::create('hr_custody_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('custody_item_id')->constrained('hr_custody_items')->restrictOnDelete();
            $table->foreignId('employee_profile_id')->constrained('hr_employee_profiles')->restrictOnDelete();
            $table->date('assigned_on');
            $table->date('returned_on')->nullable();
            $table->string('status', 32)->default('assigned');
            $table->text('acknowledgment')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['employee_profile_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_custody_assignments');
        Schema::dropIfExists('hr_custody_items');
    }
};
