<?php

namespace Tests\Feature\Admin;

use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPayoutTransactionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_filter_and_paginate_canonical_payouts(): void
    {
        $admin = $this->readyUser(true);
        $user = $this->readyUser(false);
        $this->createPayout($user, ['status' => PayoutTransaction::STATUS_PROCESSING]);
        $this->createPayout($user, [
            'status' => PayoutTransaction::STATUS_SETTLED,
            'provider' => 'campay',
        ]);

        $response = $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/payout-transactions?status=processing&country_code=CM&currency_code=XAF&per_page=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.status', 'processing')
            ->assertJsonPath('data.data.0.country_code', 'CM');

        $this->assertSame(1, count($response->json('data.data')));
    }

    public function test_admin_can_inspect_canonical_payout_without_raw_provider_response(): void
    {
        $admin = $this->readyUser(true);
        $user = $this->readyUser(false);
        $payout = $this->createPayout($user, [
            'provider_response' => ['authorization' => 'must-not-be-returned'],
            'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'],
        ]);

        $response = $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/payout-transactions/' . $payout->id)
            ->assertOk()
            ->assertJsonPath('data.payout.reference', $payout->reference)
            ->assertJsonPath('data.recipient.reference', '237670000000')
            ->assertJsonPath('data.provider.identifier', 'campay');

        $this->assertArrayNotHasKey('provider_response', $response->json('data.payout'));
        $this->assertStringNotContainsString('must-not-be-returned', $response->getContent());
    }

    public function test_non_admin_cannot_access_canonical_payout_administration(): void
    {
        $user = $this->readyUser(false);
        $payout = $this->createPayout($user);

        $this->withToken($this->issueToken($user))
            ->getJson('/api/admin/payout-transactions/' . $payout->id)
            ->assertForbidden();
    }

    private function createPayout(User $user, array $overrides = []): PayoutTransaction
    {
        $wallet = Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => 'main',
            ],
            ['status' => 'active'],
        );

        return PayoutTransaction::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-ADMIN-' . strtoupper(Str::random(10)),
            'idempotency_key' => (string) Str::uuid(),
            'network' => 'main',
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
            'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'funding_status' => 'not_required',
            'amount_sats' => 100000,
            'gross_amount_minor' => 60000,
            'recipient_amount_minor' => 59400,
            'provider_fee_minor' => 600,
            'platform_fee_minor' => 0,
            'quote_snapshot' => ['test' => true],
            'status' => PayoutTransaction::STATUS_PROCESSING,
            'provider' => 'campay',
            'provider_status' => 'PENDING',
            'provider_response' => ['safe' => 'test'],
        ], $overrides));
    }

    private function readyUser(bool $admin): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => $admin,
        ]);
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
