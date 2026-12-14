<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['developer_lightning_api_requests', 'developer_mobile_money_api_requests'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('developer_app_id')->nullable()->constrained('developer_apps')->nullOnDelete();
                $table->string('network', 30)->nullable();
            });
            DB::statement("UPDATE {$tableName} r SET developer_app_id = k.developer_app_id, network = k.network FROM developer_api_keys k WHERE r.api_key_id = k.id");
        }

        Schema::table('developer_lightning_api_requests', function (Blueprint $table): void {
            $table->dropUnique('developer_lightning_idempotency_unique');
        });
        Schema::table('developer_mobile_money_api_requests', function (Blueprint $table): void {
            $table->dropUnique('developer_mobile_money_idempotency_unique');
        });

        DB::statement("CREATE UNIQUE INDEX dev_lightning_legacy_idem_unique ON developer_lightning_api_requests (developer_account_id, network, operation, idempotency_hash) WHERE developer_app_id IS NULL");
        DB::statement("CREATE UNIQUE INDEX dev_lightning_app_idem_unique ON developer_lightning_api_requests (developer_app_id, network, operation, idempotency_hash) WHERE developer_app_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX dev_mobile_money_legacy_idem_unique ON developer_mobile_money_api_requests (developer_account_id, network, operation, idempotency_hash) WHERE developer_app_id IS NULL");
        DB::statement("CREATE UNIQUE INDEX dev_mobile_money_app_idem_unique ON developer_mobile_money_api_requests (developer_app_id, network, operation, idempotency_hash) WHERE developer_app_id IS NOT NULL");
    }

    public function down(): void
    {
        foreach (['dev_lightning_legacy_idem_unique', 'dev_lightning_app_idem_unique', 'dev_mobile_money_legacy_idem_unique', 'dev_mobile_money_app_idem_unique'] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }
        Schema::table('developer_lightning_api_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('developer_app_id');
            $table->dropColumn('network');
            $table->unique(['developer_account_id', 'operation', 'idempotency_hash'], 'developer_lightning_idempotency_unique');
        });
        Schema::table('developer_mobile_money_api_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('developer_app_id');
            $table->dropColumn('network');
            $table->unique(['developer_account_id', 'operation', 'idempotency_hash'], 'developer_mobile_money_idempotency_unique');
        });
    }
};
