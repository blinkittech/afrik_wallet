<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_limit_reservations', function (Blueprint $table): void {
            $table->dropForeign(['payout_id']);
            $table->foreignId('payout_id')->nullable()->change();
            $table->foreign('payout_id')->references('id')->on('btc_mobile_money_payouts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('payout_limit_reservations')->whereNull('payout_id')->exists()) {
            throw new RuntimeException('Cannot require a legacy payout link while canonical-only limit reservations exist.');
        }
        Schema::table('payout_limit_reservations', function (Blueprint $table): void {
            $table->dropForeign(['payout_id']);
            $table->foreignId('payout_id')->nullable(false)->change();
            $table->foreign('payout_id')->references('id')->on('btc_mobile_money_payouts')->cascadeOnDelete();
        });
    }
};
