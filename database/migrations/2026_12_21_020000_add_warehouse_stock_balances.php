<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id');
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->decimal('on_hand', 18, 4)->default(0);
            $table->decimal('reserved', 18, 4)->default(0);
            $table->bigInteger('value_cents')->default(0);
            $table->decimal('reorder_point', 14, 4)->nullable();
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'warehouse_id', 'item_id']);
            $table->foreign(['company_id', 'warehouse_id'])->references(['company_id', 'id'])
                ->on('warehouses')->cascadeOnDelete();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->index(['company_id', 'warehouse_id', 'item_id', 'movement_date', 'id'], 'movement_warehouse_history');
        });
        Schema::table('stock_layers', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('value_remaining_cents')->nullable();
            $table->index(['company_id', 'warehouse_id', 'item_id', 'id'], 'warehouse_fifo');
        });

        $this->backfill();
    }

    public function backfill(): void
    {
        // Assign the existing single pool; this is NOT a new receipt or opening journal.
        // Preserve the carrying values visible immediately before cutover.
        DB::table('companies')->whereNotNull('default_warehouse_id')
            ->select('id', 'default_warehouse_id', 'costing_method')->chunkById(100, function ($companies) {
                foreach ($companies as $company) {
                    DB::transaction(function () use ($company) {
                        $warehouse = $company->default_warehouse_id;
                        DB::table('stock_movements')->where('company_id', $company->id)
                            ->whereNull('warehouse_id')->update(['warehouse_id' => $warehouse]);
                        DB::table('stock_layers')->where('company_id', $company->id)
                            ->whereNull('warehouse_id')->update([
                                'warehouse_id' => $warehouse,
                                'value_remaining_cents' => DB::raw('ROUND(qty_remaining * unit_cost_cents)'),
                            ]);
                        $layers = DB::table('stock_layers')->where('company_id', $company->id)
                            ->selectRaw('item_id, SUM(value_remaining_cents) as cents')->groupBy('item_id');
                        $items = DB::table('items as i')->where('i.company_id', $company->id)
                            ->where('i.track_inventory', true)
                            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_balances as b')
                                ->whereColumn('b.company_id', 'i.company_id')->whereColumn('b.item_id', 'i.id'))
                            ->leftJoinSub($layers, 'l', 'i.id', '=', 'l.item_id')
                            ->selectRaw('i.company_id, ? as warehouse_id, i.id, i.qty_on_hand_cached, '.
                                ($company->costing_method === 'fifo' ? 'COALESCE(l.cents, 0)' : 'ROUND(i.qty_on_hand_cached * i.unit_cost_cents_cached)').
                                ' as value_cents, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP', [$warehouse]);
                        DB::table('stock_balances')->insertUsing([
                            'company_id', 'warehouse_id', 'item_id', 'on_hand', 'value_cents', 'created_at', 'updated_at',
                        ], $items);
                    });
                }
            });
    }

    public function down(): void
    {
        Schema::table('stock_layers', function (Blueprint $table) {
            $table->dropIndex('warehouse_fifo');
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropColumn('value_remaining_cents');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('movement_warehouse_history');
            $table->dropConstrainedForeignId('warehouse_id');
        });
        Schema::dropIfExists('stock_balances');
    }
};
