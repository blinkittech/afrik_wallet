<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('country_payout_compliance_policies', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2)->unique();
            $table->char('currency_code', 3);
            $table->boolean('kyc_required')->default(false);
            // Amounts are stored in the currency's minor unit, e.g. XAF=whole francs,
            // NGN=kobo. The currency_code on this policy defines the unit.
            $table->unsignedBigInteger('unverified_single_limit_minor')->nullable();
            $table->unsignedBigInteger('unverified_daily_limit_minor')->nullable();
            $table->unsignedBigInteger('unverified_monthly_limit_minor')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
            $table->index(['country_code', 'currency_code']);
        });

        // Existing payouts belong to the configured base market at rollout.
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->char('country_code', 2)->default('CM')->after('network');
            $table->index(['country_code', 'user_id', 'created_at'], 'btc_mm_country_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->dropIndex('btc_mm_country_user_created_idx');
            $table->dropColumn('country_code');
        });
        Schema::dropIfExists('country_payout_compliance_policies');
    }
};
