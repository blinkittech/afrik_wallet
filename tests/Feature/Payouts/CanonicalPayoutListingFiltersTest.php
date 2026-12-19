<?php

namespace Tests\Feature\Payouts;

use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CanonicalPayoutListingFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_filter_canonical_payout_history_by_status_and_corridor(): void
    {
        $user = $this->readyUser();
        $token = $this->issueToken($user);
        $this->createPayout($user, ['country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money', 'status' => PayoutTransaction::STATUS_SETTLED]);
        $this->createPayout($user, ['country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money', 'status' => PayoutTransaction::STATUS_FAILED]);
        $this->createPayout($user, ['country_code' => 'NG', 'currency_code' => 'NGN', 'payout_rail' => 'bank_transfer', 'status' => PayoutTransaction::STATUS_SETTLED]);

        $this->withToken($token)->getJson('/api/payouts?status=settled&country_code=cm&currency_code=xaf&payout_rail=mobile_money')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.country_code', 'CM')
            ->assertJsonPath('data.data.0.currency_code', 'XAF')
            ->assertJsonPath('data.data.0.status', 'settled');
    }

    public function test_customer_cannot_use_an_invalid_payout_history_filter(): void
    {
        $user = $this->readyUser();

        $this->withToken($this->issueToken($user))->getJson('/api/payouts?status=anything')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    private function readyUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'test-secret',
        ])->save();

        return $user;
    }

    private function createPayout(User $user, array $overrides = []): PayoutTransaction
    {
        // A customer has one wallet per asset/network. Reuse the wallet
        // created by user setup or by an earlier payout fixture.
        $wallet = Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => config('bitcoin.network'),
            ],
            ['status' => 'active'],
        );

        return PayoutTransaction::query()->create(array_merge([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-LIST-' . Str::upper(Str::random(8)),
            'idempotency_key' => (string) Str::uuid(), 'network' => config('bitcoin.network'),
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'wallet_source' => 'onchain',
            'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 20000, 'gross_amount_minor' => 10000,
            'recipient_amount_minor' => 9900, 'provider_fee_minor' => 100,
            'platform_fee_minor' => 0, 'quote_snapshot' => ['fixture' => true],
            'quote_expires_at' => now()->addMinutes(5),
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
        ], $overrides));
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return $token;
    }
}
