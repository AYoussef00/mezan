<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['purchase_order_lines', 'bill_lines', 'vendor_credit_lines'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table('vendor_credit_lines', function (Blueprint $table) {
            // Previously all tracked credit lines issued stock.
            $table->boolean('returns_stock')->default(true);
            $table->foreignId('source_bill_line_id')->nullable()->constrained('bill_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_credit_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_bill_line_id');
            $table->dropColumn('returns_stock');
        });

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropConstrainedForeignId('warehouse_id');
            });
        }
    }
};
