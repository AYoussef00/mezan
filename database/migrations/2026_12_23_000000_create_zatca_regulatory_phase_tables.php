<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which ZATCA e-invoicing phase applies to a company, and from when,
 * as verified regulatory facts. Fatoora credentials never decide this.
 *
 * Both tables restrict company deletion: regulatory records must be archived
 * before an organization can be purged. User columns carry no foreign key so
 * that the identity of who submitted or approved a record outlives the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zatca_regulatory_phase_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('supersedes_id')->nullable()->constrained('zatca_regulatory_phase_records')->restrictOnDelete();

            $table->string('regulatory_phase', 16);
            $table->date('phase_2_enforcement_date')->nullable();
            $table->string('phase_2_wave', 64)->nullable();
            $table->date('phase_2_notification_date')->nullable();
            $table->string('phase_2_notification_reference', 191)->nullable();
            $table->boolean('voluntary_phase_2_enabled')->default(false);
            $table->date('voluntary_phase_2_effective_date')->nullable();

            $table->string('phase_verification_source', 48);
            $table->date('evidence_effective_date')->nullable();
            $table->text('verification_notes')->nullable();
            $table->text('change_reason')->nullable();
            $table->boolean('is_backdated')->default(false);
            $table->boolean('is_downgrade')->default(false);

            $table->string('status', 16);
            $table->string('submitted_via', 16);
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at');
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('superseded_by_id')->nullable();
            $table->timestamp('superseded_at')->nullable();

            $table->boolean('single_person_exception')->default(false);
            $table->text('exception_reason')->nullable();
            $table->string('step_up_method', 32)->nullable();
            $table->timestamp('exception_notified_at')->nullable();
            $table->string('exception_notification_status', 16)->nullable();

            $table->timestamps();

            $table->unique(['company_id', 'version']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('zatca_regulatory_evidence_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('phase_record_id')->constrained('zatca_regulatory_phase_records')->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path', 255);
            $table->string('original_filename', 255);
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamp('created_at');

            $table->index(['company_id', 'sha256']);
        });

        Schema::table('company_members', function (Blueprint $table) {
            $table->json('zatca_permissions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_members', function (Blueprint $table) {
            $table->dropColumn('zatca_permissions');
        });

        Schema::dropIfExists('zatca_regulatory_evidence_files');
        Schema::dropIfExists('zatca_regulatory_phase_records');
    }
};
