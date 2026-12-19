<?php

namespace Tests\Feature\Payouts;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\UsdXafRateService;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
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

    private function registerNigeriaBankAdapter(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.ngbank.enabled' => true,
            'services.fiat_exchange_rates.NGN' => [
                'rate_milli' => 1500000,
                'source' => 'admin_configured_usd_ngn',
            ],
            'middleware.markets' => [
                'NG' => [
                    'name' => 'Nigeria',
                    'enabled' => true,
                    'currencies' => [
                        'NGN' => [
                            'name' => 'Nigerian naira',
                            'minor_unit_exponent' => 2,
                            'enabled' => true,
                            'payout_rails' => [
                                'bank_transfer' => [
                                    'enabled' => true,
                                    'operators' => ['BANK_A'],
                                    'recipient_reference_field' => 'account_number',
                                    'recipient_fields' => [
                                        'account_number' => [
                                            'label' => 'Bank account number',
                                            'required' => true,
                                            'pattern' => '^[0-9]{10}$',
                                            'max_length' => 10,
                                        ],
                                        'account_name' => [
                                            'label' => 'Account name',
                                            'required' => true,
                                            'max_length' => 100,
                                        ],
                                    ],
                                    'provider_fee_bps' => 100,
                                    'platform_fee_bps' => 25,
                                    'minimum_payout_minor' => 100,
                                    'maximum_amount_sats' => 100000000,
                                    'rate_markup_minor_per_btc' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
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
}
