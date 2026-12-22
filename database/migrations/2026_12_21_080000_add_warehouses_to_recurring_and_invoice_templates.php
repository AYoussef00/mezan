<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LINES = ['recurring_document_lines', 'invoice_template_lines'];

    public function up(): void
    {
        foreach (self::LINES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table('recurring_documents', function (Blueprint $table) {
            $table->foreignId('warehouse_authorized_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('warehouse_authorized_by_user_id'));

        foreach (self::LINES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('warehouse_id'));
        }
    }
};
