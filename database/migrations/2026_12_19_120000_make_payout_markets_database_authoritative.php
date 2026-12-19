<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payout_market_currencies', function (Blueprint $table): void {
            $table->unsignedInteger('routing_priority')->default(100)->after('adapter_identifier');
            $table->index(['payout_market_id', 'currency_code', 'payout_rail', 'enabled', 'routing_priority'], 'payout_market_route_priority_idx');
        });

        // One-time compatibility import. This preserves the existing Cameroon
        // corridor when deployments upgrade from the former config-owned market.
        // All future market creation and changes are database-managed through Admin APIs.
        if (Schema::hasTable('payout_markets')) {
            $marketId = DB::table('payout_markets')->where('country_code', 'CM')->value('id');
            $createdLegacyMarket = ! $marketId;
            if (! $marketId) {
                $marketId = DB::table('payout_markets')->insertGetId([
                    'country_code' => 'CM',
                    'country_name' => 'Cameroon',
                    'enabled' => true,
                    'default_adapter' => 'campay',
                    'metadata' => json_encode(['bootstrap_source' => 'legacy_config_migration']),
                    'change_reason' => 'One-time migration of the existing Cameroon payout market into database configuration.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $exists = DB::table('payout_market_currencies')->where([
                'payout_market_id' => $marketId,
                'currency_code' => 'XAF',
                'adapter_identifier' => 'campay',
                'payout_rail' => 'mobile_money',
            ])->exists();
            if ($createdLegacyMarket && ! $exists) {
                DB::table('payout_market_currencies')->insert([
                    'payout_market_id' => $marketId,
                    'currency_code' => 'XAF',
                    'currency_name' => 'Central African CFA franc',
                    'minor_unit_exponent' => 0,
                    'enabled' => true,
                    'adapter_identifier' => 'campay',
                    'routing_priority' => 100,
                    'payout_rail' => 'mobile_money',
                    'recipient_schema' => json_encode([
                        'operators' => ['MTN', 'ORANGE'],
                        'recipient_reference_field' => 'phone',
                        'recipient_fields' => [
                            'phone' => [
                                'label' => 'Mobile Money number',
                                'normalizer' => 'phone',
                                'required' => true,
                                'pattern' => '^2376[0-9]{8}$',
                                'max_length' => 20,
                            ],
                        ],
                    ]),
                    'minimum_payout_minor' => 500,
                    'maximum_payout_minor' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $currencyId = DB::table('payout_market_currencies')->where([
                'payout_market_id' => $marketId, 'currency_code' => 'XAF',
                'adapter_identifier' => 'campay', 'payout_rail' => 'mobile_money',
            ])->value('id');
            $legacyRate = config('services.fiat_exchange_rates.XAF.rate_milli')
                ?? config('services.usd_xaf.rate_milli');
            if ($createdLegacyMarket && $currencyId && is_numeric($legacyRate) && (int) $legacyRate > 0
                && ! DB::table('payout_currency_rates')->where('payout_market_currency_id', $currencyId)->where('enabled', true)->exists()) {
                DB::table('payout_currency_rates')->insert([
                    'payout_market_currency_id' => $currencyId,
                    'rate_milli' => (int) $legacyRate,
                    'transaction_charge_bps' => 0,
                    'fixed_charge_minor' => 0,
                    'enabled' => true,
                    'effective_at' => now(),
                    'change_reason' => 'One-time import of the existing deployment XAF exchange rate.',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('payout_market_currencies', function (Blueprint $table): void {
            $table->dropIndex('payout_market_route_priority_idx');
            $table->dropColumn('routing_priority');
        });
        // Deliberately retain imported market records. They may have been edited
        // or used for live payouts after migration, so rollback must not erase them.
    }
};
