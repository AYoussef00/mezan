<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustment_lines', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
        });

        // Posted lines are immutable. Their site is read from the original movement.
        DB::table('warehouses')->where('code', 'MAIN')->orderBy('id')
            ->eachById(function ($warehouse) {
                DB::table('stock_adjustment_lines')
                    ->whereNull('warehouse_id')
                    ->whereIn('stock_adjustment_id', DB::table('stock_adjustments')
                        ->select('id')->where('company_id', $warehouse->company_id)
                        ->whereNull('journal_entry_id')->whereNull('posted_at')->whereNull('voided_at'))
                    ->update(['warehouse_id' => $warehouse->id]);
            });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('revision')->default(1);
            $table->foreignId('counted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('stock_adjustment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'warehouse_id', 'status']);
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->decimal('snapshot_qty', 14, 4);
            $table->unsignedBigInteger('snapshot_version');
            $table->decimal('counted_qty', 14, 4)->nullable();
            $table->timestamps();
            $table->unique(['stock_count_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::table('stock_adjustment_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
