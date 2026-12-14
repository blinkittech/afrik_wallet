<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('developer_payment_requests', function (Blueprint $table): void {
            $table->dropUnique('dev_payment_requests_idempotency_unique');
            $table->dropUnique('dev_payment_requests_reference_unique');
        });

        // PostgreSQL partial indexes preserve the legacy account-level namespace
        // while allowing separate apps under one account to reuse references.
        DB::statement("CREATE UNIQUE INDEX dev_payment_requests_legacy_idem_unique ON developer_payment_requests (developer_account_id, network, idempotency_key) WHERE developer_app_id IS NULL AND idempotency_key IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX dev_payment_requests_app_idem_unique ON developer_payment_requests (developer_app_id, network, idempotency_key) WHERE developer_app_id IS NOT NULL AND idempotency_key IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX dev_payment_requests_legacy_ref_unique ON developer_payment_requests (developer_account_id, network, reference) WHERE developer_app_id IS NULL AND reference IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX dev_payment_requests_app_ref_unique ON developer_payment_requests (developer_app_id, network, reference) WHERE developer_app_id IS NOT NULL AND reference IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS dev_payment_requests_legacy_idem_unique');
        DB::statement('DROP INDEX IF EXISTS dev_payment_requests_app_idem_unique');
        DB::statement('DROP INDEX IF EXISTS dev_payment_requests_legacy_ref_unique');
        DB::statement('DROP INDEX IF EXISTS dev_payment_requests_app_ref_unique');

        Schema::table('developer_payment_requests', function (Blueprint $table): void {
            $table->unique(['developer_account_id', 'network', 'idempotency_key'], 'dev_payment_requests_idempotency_unique');
            $table->unique(['developer_account_id', 'network', 'reference'], 'dev_payment_requests_reference_unique');
        });
    }
};
