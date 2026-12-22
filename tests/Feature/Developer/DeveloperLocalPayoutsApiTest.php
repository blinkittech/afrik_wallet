<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperApp;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Services\Developer\DeveloperApiScopeCatalog;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use Mockery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperLocalPayoutsApiTest extends TestCase
{
    use RefreshDatabase;

    private function credentials(array $scopes, ?DeveloperApp $app = null): array
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $account = DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);
        if ($app) {
            $app->forceFill(['developer_account_id' => $account->id])->save();
        }
        $secret = bin2hex(random_bytes(32));
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'developer_app_id' => $app?->id,
            'name' => 'Local payout API test',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => config('bitcoin.network', 'testnet4'),
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);
        return [$user, $key, $prefix . '.' . $secret];
    }

    private function payout(User $user, DeveloperApiKey $key, array $overrides = []): PayoutTransaction
    {
        $metadata = [
            'source' => 'developer_api_v1',
            'user_api' => ['request_hash' => hash('sha256', 'fixture')],
            'developer_api' => [
                'developer_app_id' => $key->developer_app_id,
                'api_key_id' => $key->id,
            ],
            'currency_minor_unit_exponent' => 0,
        ];
        return PayoutTransaction::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => null,
            'reference' => 'AFP-' . Str::upper(Str::random(18)),
            'idempotency_key' => (string) Str::uuid(),
            'network' => $key->network,
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
            'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'funding_status' => 'not_required',
            'amount_sats' => 10000,
            'gross_amount_minor' => 1000,
            'recipient_amount_minor' => 990,
            'provider_fee_minor' => 10,
            'platform_fee_minor' => 0,
            'quote_snapshot' => [],
            'status' => PayoutTransaction::STATUS_PENDING_2FA,
            'quote_expires_at' => now()->addMinutes(5),
            'challenge_expires_at' => now()->addMinutes(5),
            'metadata' => $metadata,
        ], $overrides));
    }

    public function test_scope_catalog_contains_separate_provider_neutral_payout_permissions(): void
    {
        $keys = DeveloperApiScopeCatalog::keys();
        $this->assertContains('local_payouts:read', $keys);
        $this->assertContains('local_payouts:quote', $keys);
        $this->assertContains('local_payouts:authorize', $keys);
    }

    public function test_local_payout_routes_enforce_their_specific_scopes(): void
    {
        [, , $readToken] = $this->credentials(['local_payouts:read']);
        $this->withHeader('Authorization', 'Bearer ' . $readToken)
            ->getJson('/api/v1/local-payouts')->assertOk();

        [, , $walletToken] = $this->credentials(['wallet:read']);
        $this->withHeader('Authorization', 'Bearer ' . $walletToken)
            ->getJson('/api/v1/local-payouts')->assertStatus(403)
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_local_payout_list_and_detail_are_isolated_to_the_developer_app(): void
    {
        [$user, $keyA, $tokenA] = $this->credentials(['local_payouts:read']);
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->firstOrFail();
        $appA = DeveloperApp::query()->create(['developer_account_id' => $account->id, 'name' => 'App A', 'status' => 'active']);
        $appB = DeveloperApp::query()->create(['developer_account_id' => $account->id, 'name' => 'App B', 'status' => 'active']);
        $keyA->forceFill(['developer_app_id' => $appA->id])->save();
        $keyA->refresh();
        $keyB = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(), 'developer_app_id' => $appB->id,
            'name' => 'App B key', 'key_prefix' => 'afrik_test_' . strtoupper(bin2hex(random_bytes(6))),
            'secret_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'network' => config('bitcoin.network', 'testnet4'), 'scopes' => ['local_payouts:read'],
        ]);

        $visible = $this->payout($user, $keyA);
        $hidden = $this->payout($user, $keyB);

        $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->getJson('/api/v1/local-payouts')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $visible->id);

        $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->getJson('/api/v1/local-payouts/' . $hidden->id)
            ->assertNotFound();
    }


    public function test_application_cannot_authorize_another_app_local_payout(): void
    {
        [$user, $keyA, $tokenA] = $this->credentials(['local_payouts:authorize']);
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->firstOrFail();
        $appA = DeveloperApp::query()->create(['developer_account_id' => $account->id, 'name' => 'Authorizer App', 'status' => 'active']);
        $appB = DeveloperApp::query()->create(['developer_account_id' => $account->id, 'name' => 'Other App', 'status' => 'active']);
        $keyA->forceFill(['developer_app_id' => $appA->id])->save();
        $keyA->refresh();
        $keyB = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(), 'developer_app_id' => $appB->id,
            'name' => 'Other app key', 'key_prefix' => 'afrik_test_' . strtoupper(bin2hex(random_bytes(6))),
            'secret_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'network' => config('bitcoin.network', 'testnet4'), 'scopes' => ['local_payouts:read'],
        ]);
        $payout = $this->payout($user, $keyB);

        $this->withHeader('Authorization', 'Bearer ' . $tokenA)
            ->postJson('/api/v1/local-payouts/' . $payout->id . '/authorize', ['code' => '123456'])
            ->assertNotFound();
        }

    public function test_test_network_api_key_cannot_create_a_mainnet_lightning_payout(): void
    {
        [, $key, $token] = $this->credentials(['local_payouts:quote']);
        $key->forceFill(['lightning_network' => 'mainnet'])->save();
        config(['bitcoin.lightning.enabled' => true, 'bitcoin.lightning.network' => 'mainnet']);
        $payload = [
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_details' => ['phone' => '237670000000'],
            'amount_mode' => 'XAF', 'amount' => '5000', 'wallet_source' => 'lightning',
        ];
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payouts/quotes', $payload, ['Idempotency-Key' => 'mainnet-ln-quote-001'])
            ->assertStatus(403)->assertJsonPath('error.code', 'live_access_not_approved');
    }

    public function test_sandbox_lightning_local_payout_uses_testnet4_profile_even_when_global_default_is_mainnet(): void
    {
        [$user, $key, $token] = $this->credentials(['local_payouts:quote']);
        $key->forceFill(['network' => 'testnet4', 'lightning_network' => 'testnet4'])->save();
        config([
            'bitcoin.network' => 'main',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.network' => 'mainnet',
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.network' => 'testnet4',
        ]);

        $quotes = Mockery::mock(BtcLocalFiatQuoteService::class);
        $quotes->shouldReceive('createCanonicalForCorridor')->once()->andReturnUsing(function () use ($user, $key) {
            $this->assertSame('testnet4', config('bitcoin.network'));
            $this->assertSame('testnet4', config('bitcoin.lightning.network'));
            $this->assertTrue((bool) config('bitcoin.lightning.enabled'));
            return $this->payout($user, $key, [
                'network' => 'testnet4',
                'wallet_source' => 'lightning',
            ]);
        });
        $this->app->instance(BtcLocalFiatQuoteService::class, $quotes);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payouts/quotes', [
                'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
                'operator' => 'MTN', 'recipient_details' => ['phone' => '237670000000'],
                'amount_mode' => 'XAF', 'amount' => '5000', 'wallet_source' => 'lightning',
            ], ['Idempotency-Key' => 'sandbox-ln-quote-001'])
            ->assertCreated()
            ->assertJsonPath('data.network', 'testnet4');

        $this->assertSame('main', config('bitcoin.network'));
        $this->assertSame('mainnet', config('bitcoin.lightning.network'));
    }

    public function test_approved_sandbox_key_still_cannot_use_mainnet_lightning_for_local_payouts(): void
    {
        [$user, $key, $token] = $this->credentials(['local_payouts:quote']);
        $user->developerAccount->forceFill(['live_access_status' => DeveloperAccount::LIVE_APPROVED])->save();
        $key->forceFill(['network' => 'testnet4', 'lightning_network' => 'mainnet'])->save();
        config([
            'bitcoin.network' => 'testnet4',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.lightning.network' => 'mainnet',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning_profiles.testnet4.enabled' => true,
            'bitcoin.lightning_profiles.mainnet.enabled' => true,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payouts/quotes', [
                'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
                'operator' => 'MTN', 'recipient_details' => ['phone' => '237670000000'],
                'amount_mode' => 'XAF', 'amount' => '5000', 'wallet_source' => 'lightning',
            ], ['Idempotency-Key' => 'sandbox-mismatch-001'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'lightning_network_mismatch');
    }

    public function test_quote_requires_idempotency_key_and_rejects_missing_scope(): void
    {
        [, , $token] = $this->credentials(['local_payouts:quote']);
        $payload = [
            'country_code' => 'CM', 'currency_code' => 'XAF', 'payout_rail' => 'mobile_money',
            'operator' => 'MTN', 'recipient_details' => ['phone' => '237670000000'],
            'amount_mode' => 'XAF', 'amount' => '5000',
        ];
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/payouts/quotes', $payload)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_idempotency_key');

        [, , $readToken] = $this->credentials(['local_payouts:read']);
        $this->withHeader('Authorization', 'Bearer ' . $readToken)
            ->postJson('/api/v1/payouts/quotes', $payload, ['Idempotency-Key' => 'local-payout-001'])
            ->assertStatus(403)->assertJsonPath('error.code', 'insufficient_scope');
    }
}
