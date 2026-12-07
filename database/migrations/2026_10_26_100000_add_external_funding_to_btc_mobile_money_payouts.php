<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // QuoteService already uses these fields, but they were absent from
        // the migration set in the supplied source snapshot. Add them only
        // when the current database does not already contain them.
        $addInputMode = ! Schema::hasColumn('btc_mobile_money_payouts', 'input_mode');
        $addRequestedXaf = ! Schema::hasColumn('btc_mobile_money_payouts', 'requested_xaf');

        Schema::table('btc_mobile_money_payouts', function (Blueprint $table) use ($addInputMode, $addRequestedXaf) {
            if ($addInputMode) {
                $table->string('input_mode', 10)->default('BTC');
            }
            if ($addRequestedXaf) {
                $table->unsignedBigInteger('requested_xaf')->nullable();
            }

            $table->string('funding_source', 20)->default('internal')->index();
            $table->string('funding_status', 30)->default('not_required')->index();
            $table->foreignId('payment_wallet_address_id')->nullable()
                ->unique()->constrained('wallet_addresses')->restrictOnDelete();
            $table->foreignId('payment_bitcoin_transaction_id')->nullable()
                ->unique()->constrained('bitcoin_transactions')->restrictOnDelete();
            $table->unsignedBigInteger('received_amount_sats')->nullable();
            $table->timestamp('payment_expires_at')->nullable();
            $table->timestamp('payment_credited_at')->nullable();
            $table->text('funding_failure_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_wallet_address_id');
            $table->dropConstrainedForeignId('payment_bitcoin_transaction_id');
            $table->dropIndex(['funding_source']);
            $table->dropIndex(['funding_status']);
            $table->dropColumn([
                'funding_source', 'funding_status', 'received_amount_sats',
                'payment_expires_at', 'payment_credited_at', 'funding_failure_reason',
            ]);
        });
    }
};
