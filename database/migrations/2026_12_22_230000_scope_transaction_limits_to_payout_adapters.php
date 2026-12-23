<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transaction_limit_policies', function (Blueprint $table): void {
            $table->string('provider_identifier', 64)->nullable()->after('transaction_type');
        });
        Schema::table('transaction_limit_reservations', function (Blueprint $table): void {
            $table->string('provider_identifier', 64)->nullable()->after('transaction_type');
            $table->index(['user_id', 'transaction_type', 'provider_identifier', 'denomination', 'status', 'created_at'], 'txn_limit_usage_provider_lookup');
        });

        DB::statement('DROP INDEX IF EXISTS transaction_limit_policy_country_unique');
        DB::statement('DROP INDEX IF EXISTS transaction_limit_policy_global_unique');

        DB::statement('CREATE UNIQUE INDEX txn_limit_policy_global_provider_unique ON transaction_limit_policies (transaction_type, kyc_status, denomination) WHERE country_code IS NULL AND provider_identifier IS NULL');
        DB::statement('CREATE UNIQUE INDEX txn_limit_policy_global_adapter_unique ON transaction_limit_policies (transaction_type, kyc_status, denomination, provider_identifier) WHERE country_code IS NULL AND provider_identifier IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX txn_limit_policy_country_provider_unique ON transaction_limit_policies (transaction_type, country_code, kyc_status, denomination) WHERE country_code IS NOT NULL AND provider_identifier IS NULL');
        DB::statement('CREATE UNIQUE INDEX txn_limit_policy_country_adapter_unique ON transaction_limit_policies (transaction_type, country_code, kyc_status, denomination, provider_identifier) WHERE country_code IS NOT NULL AND provider_identifier IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS txn_limit_policy_country_adapter_unique');
        DB::statement('DROP INDEX IF EXISTS txn_limit_policy_country_provider_unique');
        DB::statement('DROP INDEX IF EXISTS txn_limit_policy_global_adapter_unique');
        DB::statement('DROP INDEX IF EXISTS txn_limit_policy_global_provider_unique');
        DB::statement('CREATE UNIQUE INDEX transaction_limit_policy_global_unique ON transaction_limit_policies (transaction_type, kyc_status, denomination) WHERE country_code IS NULL');
        DB::statement('CREATE UNIQUE INDEX transaction_limit_policy_country_unique ON transaction_limit_policies (transaction_type, country_code, kyc_status, denomination) WHERE country_code IS NOT NULL');
        Schema::table('transaction_limit_reservations', function (Blueprint $table): void {
            $table->dropIndex('txn_limit_usage_provider_lookup');
            $table->dropColumn('provider_identifier');
        });
        Schema::table('transaction_limit_policies', function (Blueprint $table): void {
            $table->dropColumn('provider_identifier');
        });
    }
};
