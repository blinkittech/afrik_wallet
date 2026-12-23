<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperMobileMoneyApiTest extends TestCase
{
    use RefreshDatabase;

    private function credentials(array $scopes): array
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);

        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        $secret = bin2hex(random_bytes(32));
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));

        $network = config('bitcoin.network', 'testnet4');

        DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Mobile Money API test',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => $network,
            'lightning_network' => $network === 'main' ? 'mainnet' : 'testnet4',
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$user, $prefix . '.' . $secret];
    }

    public function test_mobile_money_routes_require_their_specific_scopes(): void
    {
        // Sandbox authorization test. Do not inherit the production Mainnet default.
        config(['bitcoin.network' => 'testnet4']);

        [$user, $token] = $this->credentials(['mobile_money:read']);

        config([
            'services.btc_mobile_money.enabled' => true,
            'services.campay.enabled' => true,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/mobile-money/payouts')
            ->assertOk();

        [$user2, $token2] = $this->credentials(['wallet:read']);

        $this->withHeader('Authorization', 'Bearer ' . $token2)
            ->getJson('/api/v1/mobile-money/payouts')
            ->assertStatus(403);
    }

    public function test_sandbox_key_cannot_use_mainnet_lightning_through_legacy_compatibility_routes(): void
    {
        config(['bitcoin.network' => 'testnet4']);

        [, $token] = $this->credentials(['mobile_money:quote']);

        DeveloperApiKey::query()
            ->latest('id')
            ->firstOrFail()
            ->forceFill([
                'network' => 'testnet4',
                'lightning_network' => 'mainnet',
            ])
            ->save();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/mobile-money/quotes', [
                'operator' => 'MTN',
                'phone' => '237670000000',
                'amount_mode' => 'XAF',
                'amount_xaf' => '5000',
                'wallet_source' => 'lightning',
            ], [
                'Idempotency-Key' => 'legacy-sandbox-mismatch-001',
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'mobile_money_not_permitted');
    }

    public function test_quote_requires_idempotency_key_and_validates_amount_fields(): void
    {
        // This is a sandbox quote test. Explicitly use Testnet4.
        // Mainnet keys require live compliance approval.
        config(['bitcoin.network' => 'testnet4']);

        [$user, $token] = $this->credentials(['mobile_money:quote']);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/mobile-money/quotes', [
                'operator' => 'MTN',
                'phone' => '237670000000',
                'amount_mode' => 'XAF',
                'amount_xaf' => '5000',
            ])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'invalid_idempotency_key');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Idempotency-Key', 'mobile-money-test-001')
            ->postJson('/api/v1/mobile-money/quotes', [
                'operator' => 'MTN',
                'phone' => '237670000000',
                'amount_mode' => 'XAF',
                'amount_xaf' => '0',
            ])
            ->assertStatus(422);
    }
}
