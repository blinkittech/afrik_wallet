<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_risk_assessments', function (Blueprint $table): void {
            $table->foreignId('bitcoin_payout_id')->nullable()->unique()
                ->after('payout_transaction_id')->constrained('bitcoin_payouts')->restrictOnDelete();
            $table->foreignId('lightning_payment_id')->nullable()->unique()
                ->after('bitcoin_payout_id')->constrained('lightning_payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('payout_risk_assessments', 'bitcoin_payout_id')
            && (\Illuminate\Support\Facades\DB::table('payout_risk_assessments')->whereNotNull('bitcoin_payout_id')->exists()
                || \Illuminate\Support\Facades\DB::table('payout_risk_assessments')->whereNotNull('lightning_payment_id')->exists())) {
            throw new RuntimeException('Cannot roll back Bitcoin or Lightning risk assessments while assessments exist.');
        }

        Schema::table('payout_risk_assessments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lightning_payment_id');
            $table->dropConstrainedForeignId('bitcoin_payout_id');
        });
    }
};
