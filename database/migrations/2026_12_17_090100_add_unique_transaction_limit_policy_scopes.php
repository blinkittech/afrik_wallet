<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('transaction_limit_policies')
            ->select('transaction_type', 'country_code', 'kyc_status', 'denomination')
            ->groupBy('transaction_type', 'country_code', 'kyc_status', 'denomination')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->first();

        if ($duplicates) {
            throw new RuntimeException(
                'Duplicate transaction limit policy scopes exist. Resolve them manually before applying the Phase 5 unique-scope migration.'
            );
        }

        // PostgreSQL and SQLite both support partial unique indexes. Splitting
        // NULL and non-NULL country scopes avoids PostgreSQL's default behavior
        // where multiple NULL values are considered distinct in a unique key.
        DB::statement(
            'CREATE UNIQUE INDEX transaction_limit_policy_global_unique '
            .'ON transaction_limit_policies (transaction_type, kyc_status, denomination) '
            .'WHERE country_code IS NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX transaction_limit_policy_country_unique '
            .'ON transaction_limit_policies (transaction_type, country_code, kyc_status, denomination) '
            .'WHERE country_code IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS transaction_limit_policy_country_unique');
        DB::statement('DROP INDEX IF EXISTS transaction_limit_policy_global_unique');
    }
};
