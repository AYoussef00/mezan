<?php

use App\Support\InterestRequestsTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        InterestRequestsTable::ensureExists();

        Schema::table('interest_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('interest_requests', 'source')) {
                $table->string('source', 60)->default('website')->after('status');
                $table->json('details')->nullable()->after('needs');
                $table->json('attribution')->nullable()->after('details');
                $table->index(['source', 'created_at']);
            }
        });

        Schema::table('interest_requests', function (Blueprint $table) {
            $table->string('team_size')->nullable()->change();
            $table->json('needs')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('interest_requests', function (Blueprint $table) {
            $table->dropIndex(['source', 'created_at']);
            $table->dropColumn(['source', 'details', 'attribution']);
        });
    }
};
