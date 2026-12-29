<?php

namespace Tests\Feature\Payouts;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\UsdXafRateService;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use App\Models\PayoutCurrencyRate;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class MultiMarketPayoutFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function registerNigeriaBankAdapter(bool $createMarket = true): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.ngbank.enabled' => true,
            'services.fiat_exchange_rates.NGN' => [
                'rate_milli' => 1500000,
                'source' => 'admin_configured_usd_ngn',
            ],
        ]);

        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'ngbank'; }
            public function countries(): array { return ['NG']; }
            public function currencies(): array { return ['NGN']; }
            public function operators(): array { return ['BANK_A']; }
            public function rails(): array { return ['bank_transfer']; }
            public function submit(array $transfer): array { return ['status' => 'PENDING', 'reference' => 'provider-ref']; }
            public function status(string $providerReference): array { return ['status' => 'PENDING', 'reference' => $providerReference]; }
        };

        $registry = new PayoutProviderRegistry();
        $registry->register($provider);
        $this->app->instance(PayoutProviderRegistry::class, $registry);

        PayoutProviderConfiguration::query()->create([
            'identifier' => 'ngbank',
            'enabled' => true,
            'is_default' => false,
            'countries' => ['NG'],
            'currencies' => ['NGN'],
            'operators' => ['BANK_A'],
            'settings' => [],
            'change_reason' => 'Test market adapter registration.',
        ]);

        if ($createMarket) {
            $market = PayoutMarket::query()->create([
                'country_code' => 'NG', 'country_name' => 'Nigeria', 'enabled' => true,
                'default_adapter' => 'ngbank', 'change_reason' => 'Test database market configuration.',
            ]);
            $currency = PayoutMarketCurrency::query()->create([
                'payout_market_id' => $market->id, 'currency_code' => 'NGN', 'currency_name' => 'Nigerian naira',
                'minor_unit_exponent' => 2, 'enabled' => true, 'adapter_identifier' => 'ngbank',
                'routing_priority' => 10, 'payout_rail' => 'bank_transfer',
                'recipient_schema' => [
                    'operators' => ['BANK_A'], 'recipient_reference_field' => 'account_number',
                    'recipient_fields' => [
                        'account_number' => ['label' => 'Bank account number', 'required' => true, 'pattern' => '^[0-9]{10}$', 'max_length' => 10],
                        'account_name' => ['label' => 'Account name', 'required' => true, 'max_length' => 100],
                    ],
                ],
            ]);
            PayoutCurrencyRate::query()->create([
                'payout_market_currency_id' => $currency->id, 'rate_milli' => 1500000,
                'transaction_charge_bps' => 100, 'fixed_charge_minor' => 0, 'enabled' => true,
                'effective_at' => now(), 'change_reason' => 'Test NGN market rate.',
            ]);
        }
    }

    public function test_market_registry_only_advertises_a_configured_and_enabled_provider_corridor(): void
    {
        $this->registerNigeriaBankAdapter();

        $corridors = app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)->corridors();

        $this->assertCount(1, $corridors);
        $this->assertSame('NG', $corridors[0]['country_code']);
        $this->assertSame('NGN', $corridors[0]['currency_code']);
        $this->assertSame(2, $corridors[0]['minor_unit_exponent']);
        $this->assertSame(['BANK_A'], $corridors[0]['operators']);
        $this->assertSame(['ngbank'], $corridors[0]['providers']);
    }

    public function test_active_corridor_returns_operators_saved_on_the_enabled_provider_configuration(): void
    {
        $this->registerNigeriaBankAdapter();

        $market = PayoutMarket::query()->where('country_code', 'NG')->firstOrFail();
        $currency = PayoutMarketCurrency::query()->where('payout_market_id', $market->id)->firstOrFail();
        $currency->forceFill(['recipient_schema' => [
            'recipient_reference_field' => 'account_number',
            'recipient_fields' => [
                'account_number' => ['label' => 'Bank account number', 'required' => true, 'max_length' => 10],
            ],
        ]])->save();

        $corridors = app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)->corridors();

        $this->assertCount(1, $corridors);
        $this->assertSame(['BANK_A'], $corridors[0]['operators']);
        $this->assertSame(['ngbank'], $corridors[0]['providers']);

        $provider = app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)
            ->resolveProvider('NG', 'NGN', 'bank_transfer', 'BANK_A', 'ngbank');
        $this->assertSame('ngbank', $provider->identifier());
    }

    public function test_canonical_quote_uses_country_currency_and_recipient_schema_without_changing_wallet_core(): void
    {
        $this->registerNigeriaBankAdapter();

        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => config('bitcoin.network'),
            'status' => 'active',
        ]);

        $marketPrice = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $marketPrice->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => '100000.00',
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);

        $quotes = new BtcLocalFiatQuoteService($marketPrice, Mockery::mock(UsdXafRateService::class));
        $payout = $quotes->createCanonicalForCorridor(
            $user,
            'NG',
            'NGN',
            'bank_transfer',
            'BANK_A',
            null,
            ['account_number' => '0123456789', 'account_name' => 'Test Customer'],
            'NGN',
            '1000.00',
            'onchain',
            ['source' => 'multi_market_test'],
            (string) Str::uuid(),
        );

        $this->assertInstanceOf(PayoutTransaction::class, $payout);
        $this->assertSame('NG', $payout->country_code);
        $this->assertSame('NGN', $payout->currency_code);
        $this->assertSame('bank_transfer', $payout->payout_rail);
        $this->assertSame('0123456789', $payout->recipient_reference);
        $this->assertSame([
            'account_number' => '0123456789',
            'account_name' => 'Test Customer',
        ], $payout->recipient_details);
        $this->assertSame('NGN', $payout->quote_snapshot['currency_code']);
        $this->assertSame(2, $payout->quote_snapshot['currency_minor_unit_exponent']);
        $this->assertGreaterThan(0, (int) $payout->amount_sats);
        $this->assertSame(
            (int) $payout->gross_amount_minor,
            (int) $payout->recipient_amount_minor
                + (int) $payout->provider_fee_minor
                + (int) $payout->platform_fee_minor
        );
        $this->assertSame(1, PayoutTransaction::query()->whereKey($payout->id)->count());
    }


    public function test_admin_fixed_transaction_charge_is_included_in_ngn_quote_and_recipient_target(): void
    {
        // This test creates its own market and fee schedule below. Register only
        // the provider so the helper does not insert a duplicate NG country row.
        $this->registerNigeriaBankAdapter(createMarket: false);

        $market = PayoutMarket::query()->create([
            'country_code' => 'NG',
            'country_name' => 'Nigeria',
            'enabled' => true,
            'default_adapter' => 'ngbank',
        ]);
        $currency = PayoutMarketCurrency::query()->create([
            'payout_market_id' => $market->id,
            'currency_code' => 'NGN',
            'currency_name' => 'Nigerian naira',
            'minor_unit_exponent' => 2,
            'enabled' => true,
            'adapter_identifier' => 'ngbank',
            'payout_rail' => 'bank_transfer',
            'recipient_schema' => [
                'operators' => ['BANK_A'],
                'recipient_reference_field' => 'account_number',
                'recipient_fields' => [
                    'account_number' => ['required' => true, 'pattern' => '^[0-9]{10}$', 'max_length' => 10],
                    'account_name' => ['required' => true, 'max_length' => 100],
                ],
            ],
            'minimum_payout_minor' => 100,
            'maximum_payout_minor' => 100000000,
        ]);
        PayoutCurrencyRate::query()->create([
            'payout_market_currency_id' => $currency->id,
            'rate_milli' => 1500000,
            'transaction_charge_bps' => 100,
            'fixed_charge_minor' => 50,
            'enabled' => true,
            'effective_at' => now()->subMinute(),
            'change_reason' => 'Fixed fee regression test.',
        ]);

        $user = User::factory()->create();
        Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => config('bitcoin.network'),
            'status' => 'active',
        ]);
        $marketPrice = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $marketPrice->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => '100000.00',
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ]);

        $payout = (new BtcLocalFiatQuoteService($marketPrice, Mockery::mock(UsdXafRateService::class)))
            ->createCanonicalForCorridor(
                $user,
                'NG',
                'NGN',
                'bank_transfer',
                'BANK_A',
                null,
                ['account_number' => '0123456789', 'account_name' => 'Test Customer'],
                'NGN',
                '1000.00',
                'onchain',
                ['source' => 'fixed_fee_regression_test'],
                (string) Str::uuid(),
            );

        $this->assertGreaterThanOrEqual(100000, $payout->recipient_amount_minor);
        $this->assertSame(0, (int) $payout->provider_fee_minor);
        $this->assertGreaterThanOrEqual(50, (int) $payout->platform_fee_minor);
        $this->assertSame(
            (int) $payout->gross_amount_minor,
            (int) $payout->recipient_amount_minor
                + (int) $payout->provider_fee_minor
                + (int) $payout->platform_fee_minor,
        );
        $this->assertSame(50, (int) $payout->quote_snapshot['transaction_charge_fixed_minor']);
        $this->assertSame(50, (int) $payout->quote_snapshot['platform_fee_fixed_minor']);
    }

    public function test_campay_xaf_quote_adds_1_5_percent_on_top_of_exact_recipient_amount(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.fiat_payouts.campay_provider_fee_bps' => 150,
            'services.fiat_exchange_rates.XAF' => ['rate_milli' => 1000000, 'source' => 'test_xaf_rate'],
        ]);

        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN', 'ORANGE']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array { return []; }
            public function status(string $providerReference): array { return []; }
        };
        $registry = new PayoutProviderRegistry();
        $registry->register($provider);
        $this->app->instance(PayoutProviderRegistry::class, $registry);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
            'countries' => ['CM'],
            'currencies' => ['XAF'],
            'operators' => ['MTN', 'ORANGE'],
        ]);

        // Cameroon may already be present in the database-backed market
        // catalogue. Reuse the canonical row instead of inserting a duplicate
        // country code, then upsert the exact provider corridor used here.
        $market = PayoutMarket::query()->updateOrCreate(
            ['country_code' => 'CM'],
            [
                'country_name' => 'Cameroon',
                'enabled' => true,
                'default_adapter' => 'campay',
                'change_reason' => 'CamPay recipient fee test.',
            ],
        );
        $currency = PayoutMarketCurrency::query()->updateOrCreate(
            [
                'payout_market_id' => $market->id,
                'currency_code' => 'XAF',
                'adapter_identifier' => 'campay',
                'payout_rail' => 'mobile_money',
            ],
            [
                'currency_name' => 'Central African CFA franc',
                'minor_unit_exponent' => 0,
                'enabled' => true,
                'recipient_schema' => [
                    'recipient_reference_field' => 'phone',
                    'recipient_fields' => ['phone' => ['required' => true, 'normalizer' => 'phone', 'max_length' => 16]],
                ],
            ],
        );
        PayoutCurrencyRate::query()->create([
            'payout_market_currency_id' => $currency->id, 'rate_milli' => 1000000,
            'transaction_charge_bps' => 0, 'fixed_charge_minor' => 0, 'enabled' => true,
            'effective_at' => now(), 'change_reason' => 'No platform charge in provider fee test.',
        ]);

        $user = User::factory()->create();
        Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC',
            'network' => config('bitcoin.network'), 'status' => 'active',
        ]);
        $marketPrice = Mockery::mock(BitcoinUsdMarketPriceService::class);
        $marketPrice->shouldReceive('getBtcUsd')->once()->andReturn([
            'rate' => '100000.00', 'retrieved_at' => now()->toIso8601String(), 'is_stale' => false,
        ]);

        $payout = (new BtcLocalFiatQuoteService($marketPrice, Mockery::mock(UsdXafRateService::class)))
            ->createCanonicalForCorridor(
                $user, 'CM', 'XAF', 'mobile_money', 'MTN', null,
                ['phone' => '237670000000'], 'XAF', '500', 'onchain',
                ['source' => 'campay_fee_regression_test'], (string) Str::uuid(),
            );

        $this->assertSame(500, (int) $payout->recipient_amount_minor);
        $this->assertSame(8, (int) $payout->provider_fee_minor);
        $this->assertSame(0, (int) $payout->platform_fee_minor);
        $this->assertSame(508, (int) $payout->gross_amount_minor);
        $this->assertSame(150, (int) $payout->quote_snapshot['provider_fee_bps']);
        $this->assertSame('recipient_amount_minor', $payout->quote_snapshot['provider_fee_basis']);
        $this->assertSame(
            (int) $payout->gross_amount_minor,
            (int) $payout->recipient_amount_minor + (int) $payout->provider_fee_minor + (int) $payout->platform_fee_minor,
        );
    }

    public function test_recipient_validation_rejects_invalid_market_specific_account_details(): void
    {
        $this->registerNigeriaBankAdapter();

        $market = app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)
            ->market('NG', 'NGN', 'bank_transfer');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)->validateRecipient(
            $market,
            ['account_number' => '123', 'account_name' => 'Test Customer'],
            null,
        );
    }
    public function test_market_registry_does_not_fall_back_to_legacy_static_market_catalogue(): void
    {
        config(['middleware.markets' => [
            'NG' => [
                'name' => 'Nigeria', 'enabled' => true,
                'currencies' => ['NGN' => [
                    'name' => 'Nigerian naira', 'minor_unit_exponent' => 2, 'enabled' => true,
                    'payout_rails' => ['bank_transfer' => [
                        'enabled' => true, 'operators' => ['BANK_A'],
                        'recipient_reference_field' => 'account_number',
                        'recipient_fields' => ['account_number' => ['required' => true]],
                    ]],
                ]],
            ],
        ]]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Middleware\Capabilities\PayoutMarketRegistry::class)
            ->market('NG', 'NGN', 'bank_transfer');
    }


}
