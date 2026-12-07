<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->string('wallet_source', 20)->default('onchain')->index();
        });

        // Earlier Lightning payouts used funding_source=lightning. Preserve
        // their meaning while separating wallet rail from funding method.
        DB::table('btc_mobile_money_payouts')
            ->where('funding_source', 'lightning')
            ->update([
                'wallet_source' => 'lightning',
                'funding_source' => 'external',
            ]);
    }

    public function down(): void
    {
        // Do not rewrite live payout history when rolling back. Restore the
        // legacy enum representation before dropping the new dimension.
        DB::table('btc_mobile_money_payouts')
            ->where('wallet_source', 'lightning')
            ->where('funding_source', 'external')
            ->update(['funding_source' => 'lightning']);

        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->dropIndex(['wallet_source']);
            $table->dropColumn('wallet_source');
        });
    }
};
