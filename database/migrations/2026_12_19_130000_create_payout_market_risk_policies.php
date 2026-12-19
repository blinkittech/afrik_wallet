<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payout_market_risk_policies', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2);
            $table->char('currency_code', 8);
            $table->unsignedBigInteger('manual_review_threshold_minor')->nullable();
            $table->unsignedInteger('max_transactions_per_hour')->nullable();
            $table->unsignedBigInteger('max_amount_per_hour')->nullable();
            $table->boolean('enabled')->default(true)->index();
            $table->foreignUuid('updated_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
            $table->unique(['country_code', 'currency_code'], 'payout_market_risk_country_currency_unique');
        });

        // One-time import of legacy environment-backed risk thresholds. The
        // database becomes authoritative for every imported scope, while the
        // runtime retains a temporary fallback for deployments that add a new
        // scope before configuring its policy through the Admin API.
        $thresholds = (array) config('customer_kyc.risk.manual_review_thresholds', []);
        $velocity = (array) config('customer_kyc.risk.velocity_limits', []);
        $scopes = [];
        foreach ($thresholds as $country => $currencies) {
            foreach ((array) $currencies as $currency => $amount) {
                if (is_numeric($amount) && (int) $amount > 0) {
                    $scopes[strtoupper((string) $country)][strtoupper((string) $currency)]['manual_review_threshold_minor'] = (int) $amount;
                }
            }
        }
        foreach ($velocity as $country => $currencies) {
            foreach ((array) $currencies as $currency => $limits) {
                $limits = (array) $limits;
                $scopes[strtoupper((string) $country)][strtoupper((string) $currency)] = array_merge(
                    $scopes[strtoupper((string) $country)][strtoupper((string) $currency)] ?? [],
                    [
                        'max_transactions_per_hour' => isset($limits['max_transactions_per_hour']) ? (int) $limits['max_transactions_per_hour'] : null,
                        'max_amount_per_hour' => isset($limits['max_amount_per_hour']) ? (int) $limits['max_amount_per_hour'] : null,
                    ]
                );
            }
        }
        foreach ($scopes as $country => $currencies) {
            foreach ($currencies as $currency => $values) {
                DB::table('payout_market_risk_policies')->updateOrInsert(
                    ['country_code' => $country, 'currency_code' => $currency],
                    array_merge([
                        'manual_review_threshold_minor' => null,
                        'max_transactions_per_hour' => null,
                        'max_amount_per_hour' => null,
                        'enabled' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ], $values)
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_market_risk_policies');
    }
};
