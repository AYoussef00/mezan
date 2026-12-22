<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('transfer_no', 32);
            $table->date('transfer_date');
            foreach (['from_warehouse_id', 'to_warehouse_id'] as $field) {
                $table->unsignedBigInteger($field);
                $table->foreign(['company_id', $field])->references(['company_id', 'id'])->on('warehouses');
            }
            $table->string('status', 32)->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'transfer_no']);
            $table->index(['company_id', 'status', 'transfer_date']);
        });

        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->decimal('quantity', 14, 4);
            foreach (['reserved', 'shipped', 'received', 'returned', 'shortage', 'cancelled'] as $field) {
                $table->decimal($field, 14, 4)->default(0);
            }
            $table->unique(['stock_transfer_id', 'item_id']);
        });

        // A ship event is the shipment document. Each settlement points to exactly one shipment.
        Schema::create('stock_transfer_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->string('action', 24);
            $table->date('event_date');
            $table->foreignId('shipment_id')->nullable()->constrained('stock_transfer_events');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained('company_api_keys')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->text('notes')->nullable();
            $table->json('details');
            $table->char('request_key', 64);
            $table->char('request_hash', 64);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'request_key']);
            $table->index(['stock_transfer_id', 'action', 'event_date'], 'ste_document_date');
        });

        // One row per consumed layer, or one exact-value row for weighted average.
        Schema::create('stock_shipment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipment_id')->constrained('stock_transfer_events')->cascadeOnDelete();
            $table->foreignId('stock_transfer_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('issue_movement_id')->constrained('stock_movements');
            $table->unsignedBigInteger('source_layer_id')->nullable();
            $table->foreignId('transit_account_id')->nullable()->constrained('accounts');
            $table->decimal('quantity', 14, 4);
            $table->decimal('remaining_qty', 14, 4);
            $table->bigInteger('unit_cost_cents');
            $table->bigInteger('cost_cents');
            $table->bigInteger('remaining_cents');
            $table->index(['company_id', 'item_id', 'remaining_qty'], 'ssl_transit');
        });

        Schema::create('stock_shipment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_shipment_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('receipt_movement_id')->nullable()->constrained('stock_movements');
            $table->decimal('quantity', 14, 4);
            $table->bigInteger('cost_cents');
            $table->unique(['stock_transfer_event_id', 'stock_shipment_line_id'], 'ssa_one_per_event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_shipment_allocations');
        Schema::dropIfExists('stock_shipment_lines');
        Schema::dropIfExists('stock_transfer_events');
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
    }
};
