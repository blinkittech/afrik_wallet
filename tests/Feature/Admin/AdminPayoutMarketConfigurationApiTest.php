<?php

namespace Tests\Feature\Admin;

use App\Models\PayoutMarket;
use App\Models\PayoutMarketCurrency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPayoutMarketConfigurationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_market_catalogue_returns_currency_ids_needed_for_rate_and_disable_operations(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => true,
        ]);

        $market = PayoutMarket::query()->create([
            'country_code' => 'NG',
            'country_name' => 'Nigeria',
            'enabled' => true,
            'default_adapter' => 'graph',
        ]);

        $currency = PayoutMarketCurrency::query()->create([
            'payout_market_id' => $market->id,
            'currency_code' => 'NGN',
            'currency_name' => 'Naira',
            'minor_unit_exponent' => 2,
            'enabled' => true,
            'adapter_identifier' => 'graph',
            'payout_rail' => 'bank_transfer',
            'recipient_schema' => [
                'recipient_reference_field' => 'account_number',
                'recipient_fields' => [
                    'account_number' => ['label' => 'Account number', 'required' => true],
                    'bank_code' => ['label' => 'Bank', 'required' => true],
                    'beneficiary_name' => ['label' => 'Beneficiary name', 'required' => true],
                ],
            ],
        ]);

        $token = Str::random(80);
        $admin->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $response = $this->withToken($token)
            ->getJson('/api/admin/payout-markets')
            ->assertOk();

        // Seeded markets such as CM may sort before NG. Do not assume that
        // Nigeria is always the first item in the catalogue response.
        $nigeria = collect($response->json('data'))
            ->firstWhere('country_code', 'NG');

        $this->assertNotNull($nigeria, 'Nigeria must be present in the payout market catalogue.');

        $nigeriaCurrency = collect($nigeria['currencies'] ?? [])
            ->first(fn (array $item): bool =>
                (string) ($item['id'] ?? '') === (string) $currency->id
                && ($item['currency_code'] ?? null) === 'NGN'
            );

        $this->assertNotNull(
            $nigeriaCurrency,
            'The Nigeria catalogue entry must expose the persisted NGN currency ID and code.'
        );
    }
}
