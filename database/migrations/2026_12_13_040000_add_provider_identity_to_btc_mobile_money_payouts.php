<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('btc_mobile_money_payouts', 'provider')) {
            Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
                $table->string('provider', 40)->nullable()->after('submission_started_at')->index();
            });
        }

        // Before provider identity was persisted, CamPay was the only adapter
        // registered in this application. Backfill only payouts whose dispatch
        // had already been claimed, leaving quotes and undispatched rows null.
        DB::table('btc_mobile_money_payouts')
            ->whereNull('provider')
            ->whereNotNull('submission_started_at')
            ->update(['provider' => 'campay']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('btc_mobile_money_payouts', 'provider')) {
            Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
                $table->dropIndex(['provider']);
                $table->dropColumn('provider');
            });
        }
    }
};
