<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('btc_mobile_money_payouts', 'refunded_at')) {
            Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
                $table->timestamp('refunded_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('btc_mobile_money_payouts', 'refunded_at')) {
            Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
                $table->dropColumn('refunded_at');
            });
        }
    }
};
