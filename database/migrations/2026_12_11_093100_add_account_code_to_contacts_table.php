<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('account_code', 50)->nullable()->after('account_no');
        });

        DB::table('contacts')
            ->where('notes', 'like', '%Account code:%')
            ->orderBy('id')
            ->lazyById()
            ->each(function (object $contact): void {
                if (preg_match('/Account code:\s*(\S+)/', (string) $contact->notes, $match) !== 1) {
                    return;
                }

                $notes = trim((string) preg_replace('/\n?Account code:\s*\S+/', '', (string) $contact->notes));

                DB::table('contacts')->where('id', $contact->id)->update([
                    'account_code' => $match[1],
                    'notes' => $notes === '' ? null : $notes,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('account_code');
        });
    }
};
