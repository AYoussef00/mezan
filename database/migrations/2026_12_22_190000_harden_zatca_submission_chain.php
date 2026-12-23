<?php

use App\Support\Database\PostedGuardTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves each company's ZATCA ICV/PIH chain out of companies.settings into a
 * row-locked table, adds an append-only chain ledger, immutable XML artifact
 * records and a submission audit log, and gives documents a worker lease.
 *
 * Existing chain state is carried over as-is; the legacy settings keys are
 * left in place untouched.
 */
return new class extends Migration
{
    private const DOCUMENTS = [
        'invoices' => ['invoice_lines', 'invoice_id', 'App\\Models\\Invoice'],
        'credit_memos' => ['credit_memo_lines', 'credit_memo_id', 'App\\Models\\CreditMemo'],
    ];

    public function up(): void
    {
        Schema::create('zatca_chains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('device_key', 191);
            $table->string('environment', 20)->nullable();
            $table->unsignedBigInteger('last_icv')->default(0);
            $table->string('last_invoice_hash', 128)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'device_key']);
        });

        Schema::create('zatca_chain_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zatca_chain_id')->constrained('zatca_chains')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('icv');
            $table->string('documentable_type', 100);
            $table->unsignedBigInteger('documentable_id');
            $table->uuid('document_uuid');
            $table->string('invoice_hash', 128);
            $table->string('previous_invoice_hash', 128);
            $table->timestamp('created_at')->nullable();

            $table->unique(['zatca_chain_id', 'icv']);
            $table->unique(['zatca_chain_id', 'documentable_type', 'documentable_id'], 'zatca_chain_entries_document_unique');
        });

        Schema::create('zatca_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('documentable_type', 100);
            $table->unsignedBigInteger('documentable_id');
            $table->string('kind', 32);
            $table->string('disk', 64);
            $table->string('path');
            $table->char('sha256', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedBigInteger('icv')->nullable();
            $table->uuid('document_uuid')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['disk', 'path']);
            $table->index(['documentable_type', 'documentable_id']);
        });

        Schema::create('zatca_submission_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('zatca_chain_id')->nullable()->constrained('zatca_chains')->nullOnDelete();
            $table->string('device_key', 191)->nullable();
            $table->string('documentable_type', 100)->nullable();
            $table->unsignedBigInteger('documentable_id')->nullable();
            $table->uuid('document_uuid')->nullable();
            $table->unsignedBigInteger('icv')->nullable();
            $table->string('operation', 48);
            $table->unsignedInteger('attempt')->default(0);
            $table->string('status_from', 40)->nullable();
            $table->string('status_to', 40)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_class', 48)->nullable();
            $table->string('message', 1000)->nullable();
            $table->json('response')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'created_at']);
            $table->index(['documentable_type', 'documentable_id']);
        });

        foreach (array_keys(self::DOCUMENTS) as $documents) {
            Schema::table($documents, function (Blueprint $table) {
                $table->foreignId('zatca_chain_id')->nullable()->after('zatca_response')->constrained('zatca_chains')->nullOnDelete();
                $table->unsignedInteger('zatca_attempts')->default(0)->after('zatca_chain_id');
                $table->timestamp('zatca_lease_until')->nullable()->after('zatca_attempts');
                $table->string('zatca_error_class', 48)->nullable()->after('zatca_lease_until');

                $table->index(['zatca_status', 'zatca_lease_until']);
            });
        }

        // The new columns must be writable on posted documents.
        foreach (self::DOCUMENTS as $header => [$child, $foreignKey]) {
            PostedGuardTriggers::refreshDocument($header, $child, $foreignKey);
        }

        $this->carryOverChains();
    }

    public function down(): void
    {
        foreach (array_keys(self::DOCUMENTS) as $documents) {
            Schema::table($documents, function (Blueprint $table) {
                $table->dropIndex(['zatca_status', 'zatca_lease_until']);
                $table->dropConstrainedForeignId('zatca_chain_id');
                $table->dropColumn(['zatca_attempts', 'zatca_lease_until', 'zatca_error_class']);
            });
        }

        foreach (self::DOCUMENTS as $header => [$child, $foreignKey]) {
            PostedGuardTriggers::refreshDocument($header, $child, $foreignKey);
        }

        Schema::dropIfExists('zatca_submission_logs');
        Schema::dropIfExists('zatca_artifacts');
        Schema::dropIfExists('zatca_chain_entries');
        Schema::dropIfExists('zatca_chains');
    }

    /**
     * One chain row per company that has ever been onboarded, starting where
     * the JSON chain stood. A document that held the old one-at-a-time
     * reservation was already signed into the chain, so it is linked as the
     * newest entry and the counter moves past it.
     */
    private function carryOverChains(): void
    {
        DB::table('companies')->whereNotNull('settings')->orderBy('id')->each(function (object $company) {
            $zatca = (array) (json_decode((string) $company->settings, true)['zatca'] ?? []);
            if ($zatca === [] || (blank($zatca['csid'] ?? null) && blank($zatca['egs_serial'] ?? null))) {
                return;
            }

            $now = now();
            $deviceKey = filled($zatca['egs_serial'] ?? null) ? (string) $zatca['egs_serial'] : 'manual';
            if (DB::table('zatca_chains')->where('company_id', $company->id)->where('device_key', $deviceKey)->exists()) {
                return;
            }
            $lastIcv = max(0, (int) ($zatca['icv'] ?? 0));
            $lastHash = filled($zatca['previous_invoice_hash'] ?? null) ? (string) $zatca['previous_invoice_hash'] : null;

            $chainId = DB::table('zatca_chains')->insertGetId([
                'company_id' => $company->id,
                'device_key' => $deviceKey,
                'environment' => $zatca['environment'] ?? 'simulation',
                'last_icv' => $lastIcv,
                'last_invoice_hash' => $lastHash,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $held = $this->heldDocument($company->id, (string) ($zatca['reserved_document'] ?? ''), (int) ($zatca['reserved_icv'] ?? 0));
            if ($held === null || $held['row']->zatca_icv <= $lastIcv) {
                return;
            }

            $raw = base64_decode((string) $held['row']->zatca_invoice_hash, true);
            if (! is_string($raw) || $raw === '') {
                return;
            }

            DB::table('zatca_chain_entries')->insert([
                'zatca_chain_id' => $chainId,
                'company_id' => $company->id,
                'icv' => (int) $held['row']->zatca_icv,
                'documentable_type' => $held['type'],
                'documentable_id' => $held['row']->id,
                'document_uuid' => (string) $held['row']->uuid,
                'invoice_hash' => (string) $held['row']->zatca_invoice_hash,
                'previous_invoice_hash' => (string) ($held['row']->zatca_previous_hash ?: $lastHash ?: ''),
                'created_at' => $now,
            ]);

            DB::table('zatca_chains')->where('id', $chainId)->update([
                'last_icv' => (int) $held['row']->zatca_icv,
                'last_invoice_hash' => base64_encode(bin2hex($raw)),
                'updated_at' => $now,
            ]);

            DB::table($held['table'])->where('id', $held['row']->id)->update(['zatca_chain_id' => $chainId]);
        });
    }

    /**
     * @return array{table: string, type: string, row: object}|null
     */
    private function heldDocument(int $companyId, string $reservedDocument, int $reservedIcv): ?array
    {
        if ($reservedIcv < 1 || ! preg_match('/^(invoice|credit-memo):(\d+)$/', $reservedDocument, $match)) {
            return null;
        }

        $table = $match[1] === 'invoice' ? 'invoices' : 'credit_memos';
        $row = DB::table($table)
            ->where('company_id', $companyId)
            ->where('id', (int) $match[2])
            ->where('zatca_icv', $reservedIcv)
            ->whereNotNull('zatca_xml_path')
            ->whereNotNull('zatca_invoice_hash')
            ->whereNotNull('uuid')
            ->first();

        return $row === null ? null : ['table' => $table, 'type' => self::DOCUMENTS[$table][2], 'row' => $row];
    }
};
