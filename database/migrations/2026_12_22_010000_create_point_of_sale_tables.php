<?php

use App\Support\Database\PostedGuardTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Point of sale: registers (one paired device each), cash sessions, drawer
 * movements, split tenders, and the POS identity of a sales receipt. A device
 * numbers its own receipts (register code + sequence) so it can sell offline;
 * client_uuid makes every synced event idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->string('kind', 20)->default('other')->after('name');
            $table->foreignId('account_id')->nullable()->after('kind')->constrained('accounts')->nullOnDelete();
        });
        DB::table('payment_methods')->where('is_cheque', false)->where('name', 'Cash')->update(['kind' => 'cash']);
        DB::table('payment_methods')->where('is_cheque', false)->where('is_card', true)->update(['kind' => 'card']);

        Schema::create('pos_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('code', 8);
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('cash_account_id')->constrained('accounts')->restrictOnDelete();
            $table->unsignedSmallInteger('paper_width')->default(80);
            $table->boolean('prices_include_tax')->default(true);
            $table->text('receipt_footer')->nullable();
            $table->decimal('max_discount_pct', 5, 2)->default(0);
            $table->string('manager_pin_hash', 64)->nullable();
            $table->string('manager_pin_salt', 32)->nullable();
            $table->string('device_token_hash', 64)->nullable()->unique();
            $table->string('device_label', 120)->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('pos_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained()->restrictOnDelete();
            $table->uuid('client_uuid');
            $table->string('status', 12)->default('open');
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('opening_float_cents')->default(0);
            $table->bigInteger('opening_book_cents')->default(0);
            $table->bigInteger('expected_cash_cents')->nullable();
            $table->bigInteger('counted_cash_cents')->nullable();
            $table->bigInteger('difference_cents')->nullable();
            $table->json('counted_breakdown')->nullable();
            $table->foreignId('transfer_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->bigInteger('transfer_cents')->default(0);
            $table->foreignId('closing_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'client_uuid']);
            $table->index(['pos_register_id', 'status']);
        });

        Schema::create('pos_cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_session_id')->constrained()->restrictOnDelete();
            $table->uuid('client_uuid');
            $table->string('direction', 4);
            $table->bigInteger('amount_cents');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('reason', 191);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'client_uuid']);
        });

        Schema::table('sales_receipts', function (Blueprint $table) {
            $table->string('kind', 10)->default('sale')->after('status');
            $table->foreignId('refund_of_sales_receipt_id')->nullable()->after('kind')->constrained('sales_receipts')->restrictOnDelete();
            $table->boolean('prices_include_tax')->default(false)->after('total_cents');
            $table->foreignId('pos_register_id')->nullable()->after('memo')->constrained()->restrictOnDelete();
            $table->foreignId('pos_session_id')->nullable()->after('pos_register_id')->constrained()->restrictOnDelete();
            $table->uuid('client_uuid')->nullable()->after('pos_session_id');
            $table->unsignedBigInteger('device_sequence')->nullable()->after('client_uuid');
            $table->timestamp('issued_at')->nullable()->after('device_sequence');
            $table->bigInteger('change_cents')->default(0)->after('issued_at');
            $table->uuid('uuid')->nullable()->after('change_cents');
            $table->text('zatca_qr')->nullable()->after('uuid');
            $table->text('pos_sync_error')->nullable()->after('zatca_qr');

            $table->unique(['company_id', 'client_uuid']);
            $table->index(['pos_session_id', 'status']);
        });

        Schema::table('sales_receipt_lines', function (Blueprint $table) {
            $table->foreignId('source_line_id')->nullable()->after('item_id')
                ->constrained('sales_receipt_lines')->restrictOnDelete();
        });

        Schema::create('sales_receipt_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('kind', 20);
            $table->bigInteger('amount_cents');
            $table->bigInteger('tendered_cents')->nullable();
            $table->string('reference', 100)->nullable();
            $table->unsignedSmallInteger('line_order')->default(0);
            $table->timestamps();
        });

        PostedGuardTriggers::refreshDocument('sales_receipts', 'sales_receipt_lines', 'sales_receipt_id');
        PostedGuardTriggers::refreshChild('sales_receipts', 'sales_receipt_payments', 'sales_receipt_id');
    }

    public function down(): void
    {
        PostedGuardTriggers::dropChild('sales_receipt_payments');
        Schema::dropIfExists('sales_receipt_payments');

        Schema::table('sales_receipt_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_line_id');
        });

        // MySQL backs the foreign keys with these indexes, so the keys go first.
        Schema::table('sales_receipts', function (Blueprint $table) {
            $table->dropForeign(['refund_of_sales_receipt_id']);
            $table->dropForeign(['pos_register_id']);
            $table->dropForeign(['pos_session_id']);
        });
        Schema::table('sales_receipts', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'client_uuid']);
            $table->dropIndex(['pos_session_id', 'status']);
            $table->dropColumn([
                'kind', 'refund_of_sales_receipt_id', 'prices_include_tax', 'pos_register_id', 'pos_session_id',
                'client_uuid', 'device_sequence', 'issued_at', 'change_cents', 'uuid', 'zatca_qr', 'pos_sync_error',
            ]);
        });

        PostedGuardTriggers::refreshDocument('sales_receipts', 'sales_receipt_lines', 'sales_receipt_id');

        Schema::dropIfExists('pos_cash_movements');
        Schema::dropIfExists('pos_sessions');
        Schema::dropIfExists('pos_registers');

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
            $table->dropColumn('kind');
        });
    }
};
