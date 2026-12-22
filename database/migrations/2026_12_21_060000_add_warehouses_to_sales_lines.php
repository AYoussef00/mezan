<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['invoice_lines', 'sales_receipt_lines', 'sales_order_lines', 'credit_memo_lines'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->decimal('reserved_quantity', 20, 4)->default(0);
        });

        Schema::table('credit_memo_lines', function (Blueprint $table) {
            $table->foreignId('source_invoice_line_id')->nullable()->constrained('invoice_lines')->restrictOnDelete();
            $table->boolean('return_to_stock')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('credit_memo_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_invoice_line_id');
            $table->dropColumn('return_to_stock');
        });
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->dropColumn('reserved_quantity'));
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('warehouse_id'));
        }
    }
};
