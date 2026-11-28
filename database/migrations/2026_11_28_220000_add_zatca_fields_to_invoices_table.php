<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->after('invoice_no');
            $table->string('zatca_document_type', 32)->nullable()->after('uuid');
            $table->string('zatca_status', 32)->nullable()->after('zatca_document_type');
            $table->unsignedInteger('zatca_icv')->nullable()->after('zatca_status');
            $table->string('zatca_invoice_hash', 128)->nullable()->after('zatca_icv');
            $table->string('zatca_previous_hash', 128)->nullable()->after('zatca_invoice_hash');
            $table->text('zatca_qr')->nullable()->after('zatca_previous_hash');
            $table->string('zatca_xml_path')->nullable()->after('zatca_qr');
            $table->timestamp('zatca_submitted_at')->nullable()->after('zatca_xml_path');
            $table->json('zatca_response')->nullable()->after('zatca_submitted_at');

            $table->unique(['company_id', 'uuid']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'uuid']);
            $table->dropColumn([
                'uuid',
                'zatca_document_type',
                'zatca_status',
                'zatca_icv',
                'zatca_invoice_hash',
                'zatca_previous_hash',
                'zatca_qr',
                'zatca_xml_path',
                'zatca_submitted_at',
                'zatca_response',
            ]);
        });
    }
};
