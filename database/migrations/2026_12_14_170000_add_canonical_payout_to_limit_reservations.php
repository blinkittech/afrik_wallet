<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_limit_reservations', function (Blueprint $table): void {
            $table->foreignId('payout_transaction_id')->nullable()->unique()
                ->after('payout_id')->constrained('payout_transactions')->restrictOnDelete();
        });

        // PostgreSQL does not allow the joined table alias in the SET clause
        // of the UPDATE statement Laravel generates for a joined query builder
        // update. Use a correlated subquery instead.
        DB::statement(<<<'SQL'
            UPDATE payout_limit_reservations AS reservations
            SET payout_transaction_id = (
                SELECT transactions.id
                FROM payout_transactions AS transactions
                WHERE transactions.legacy_btc_mobile_money_payout_id = reservations.payout_id
                LIMIT 1
            )
            WHERE reservations.payout_transaction_id IS NULL
              AND EXISTS (
                SELECT 1
                FROM payout_transactions AS transactions
                WHERE transactions.legacy_btc_mobile_money_payout_id = reservations.payout_id
              )
        SQL);
    }

    public function down(): void
    {
        Schema::table('payout_limit_reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payout_transaction_id');
        });
    }
};
