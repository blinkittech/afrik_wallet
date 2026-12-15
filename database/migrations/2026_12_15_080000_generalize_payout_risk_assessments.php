<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_risk_assessments', function (Blueprint $table): void {
            $table->dropForeign(['payout_id']);
            $table->foreignId('payout_id')->nullable()->change();
            $table->foreignId('payout_transaction_id')->nullable()->unique()
                ->after('payout_id')->constrained('payout_transactions')->restrictOnDelete();
            $table->foreign('payout_id')->references('id')->on('btc_mobile_money_payouts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('payout_risk_assessments', 'payout_transaction_id')
            && DB::table('payout_risk_assessments')->whereNotNull('payout_transaction_id')->exists()) {
            throw new RuntimeException('Cannot roll back generic payout risk assessments while canonical assessments exist.');
        }

        Schema::table('payout_risk_assessments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payout_transaction_id');
            $table->dropForeign(['payout_id']);
            $table->foreignId('payout_id')->nullable(false)->change();
            $table->foreign('payout_id')->references('id')->on('btc_mobile_money_payouts')->cascadeOnDelete();
        });
    }
};
