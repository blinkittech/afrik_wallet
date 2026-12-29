<?php

namespace Tests\Feature;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DeveloperApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.networks.testnet4.url' => 'http://127.0.0.1:48332',
            'bitcoin.networks.testnet4.username' => 'sandbox-user',
            'bitcoin.networks.testnet4.password' => 'sandbox-password',
        ]);
    }

    private function readyUser(bool $developerAccount = true): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);

        if ($developerAccount) {
            DeveloperAccount::query()->create([
                'user_id' => $user->getKey(),
                'status' => DeveloperAccount::STATUS_ACTIVE,
                'activated_at' => now(),
                'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
            ]);
        }

        return $user;
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }

    private function createKey(User $user, array $scopes = ['wallet:read', 'wallet:receive', 'transactions:read']): array
    {
        $identifier = bin2hex(random_bytes(8));
        $prefix = 'afrik_test_sk_'.$identifier;
        $secret = bin2hex(random_bytes(32));
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Feature test key',
            'key_prefix' => $prefix,
            'publishable_key' => 'afrik_test_pk_'.$identifier,
            'secret_hash' => hash('sha256', $secret),
            'network' => 'testnet4',
            'lightning_network' => 'testnet4',
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix.'.'.$secret];
    }

    public function test_api_rejects_a_missing_or_invalid_key(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_api_key');
        $this->withToken('not-a-valid-key')->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_invalid_developer_keys_are_rate_limited_by_source_ip_without_blocking_valid_keys(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.24']);
        $rateKey = 'afrik-developer-api-invalid-ip:' . hash('sha256', '198.51.100.24');
        RateLimiter::clear($rateKey);

        $this->withToken('unknown_prefix.secret-value')
            ->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_api_key');

        $user = $this->readyUser();
        [, $validKey] = $this->createKey($user);

        $this->withToken($validKey)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('success', true);

        RateLimiter::clear($rateKey);
    }

    public function test_repeated_invalid_developer_keys_are_rejected_before_further_key_lookup(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25']);
        $rateKey = 'afrik-developer-api-invalid-ip:' . hash('sha256', '198.51.100.25');
        RateLimiter::clear($rateKey);

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->withToken('unknown_prefix.secret-value')
                ->getJson('/api/v1/me')
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'invalid_api_key');
        }

        $this->withToken('unknown_prefix.secret-value')
            ->getJson('/api/v1/me')
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'rate_limit_exceeded');

        RateLimiter::clear($rateKey);
    }

    public function test_valid_key_can_read_its_account_context(): void
    {
        $user = $this->readyUser();
        [$key, $plainTextKey] = $this->createKey($user);

        $this->withToken($plainTextKey)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.uuid', $user->getKey())
            ->assertJsonPath('data.api_key_prefix', $key->key_prefix)
            ->assertJsonPath('data.api_key_id', $key->id)
            ->assertJsonPath('data.developer_app_id', $key->developer_app_id);
    }

    public function test_api_key_cannot_use_an_endpoint_outside_its_scopes(): void
    {
        $user = $this->readyUser();
        [, $plainTextKey] = $this->createKey($user, ['wallet:read']);

        $this->withToken($plainTextKey)
            ->postJson('/api/v1/wallet/address')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_revoked_api_key_is_rejected(): void
    {
        $user = $this->readyUser();
        [$key, $plainTextKey] = $this->createKey($user);
        $key->forceFill(['revoked_at' => now()])->save();

        $this->withToken($plainTextKey)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_api_key_secret_is_only_returned_once_and_only_hash_is_stored(): void
    {
        $user = $this->readyUser();
        $response = $this->withToken($this->issueToken($user))->postJson('/api/developer/api-keys', [
            'name' => 'Test integration',
            'scopes' => ['wallet:read', 'transactions:read'],
            'expires_in_days' => 90,
        ])->assertCreated();

        $plainTextKey = $response->json('data.secret_key');
        $this->assertIsString($plainTextKey);
        $this->assertStringContainsString('.', $plainTextKey);

        $key = DeveloperApiKey::query()->where('user_id', $user->getKey())->where('name', 'Test integration')->firstOrFail();
        [, $secret] = explode('.', $plainTextKey, 2);
        $this->assertSame(hash('sha256', $secret), $key->secret_hash);
        $this->assertNotSame($plainTextKey, $key->secret_hash);
        $this->assertArrayNotHasKey('secret_key', $this->withToken($this->issueToken($user))->getJson('/api/developer/api-keys')->json('data.data.0'));
    }

    public function test_active_api_key_can_be_rotated_without_revoking_the_previous_key(): void
    {
        $user = $this->readyUser();
        [$oldKey] = $this->createKey($user, ['wallet:read', 'wallet:receive']);

        $response = $this->withToken($this->issueToken($user))
            ->postJson("/api/developer/api-keys/{$oldKey->id}/rotate")
            ->assertCreated();
        $plainTextKey = $response->json('data.secret_key');
        $this->assertIsString($plainTextKey);
        $this->assertNull($oldKey->fresh()->revoked_at);

        $replacement = DeveloperApiKey::query()->where('user_id', $user->getKey())->where('id', '!=', $oldKey->id)->latest('id')->firstOrFail();
        $this->assertSame($oldKey->name, $replacement->name);
        $this->assertSame($oldKey->network, $replacement->network);
        $this->assertSame($oldKey->scopes, $replacement->scopes);
        $this->assertEquals($oldKey->expires_at->timestamp, $replacement->expires_at->timestamp);
        [, $secret] = explode('.', $plainTextKey, 2);
        $this->assertSame(hash('sha256', $secret), $replacement->secret_hash);
    }

    public function test_expired_or_revoked_api_keys_cannot_be_rotated(): void
    {
        $user = $this->readyUser();
        [$expired] = $this->createKey($user);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        [$revoked] = $this->createKey($user);
        $revoked->forceFill(['revoked_at' => now()])->save();

        $token = $this->issueToken($user);
        $this->withToken($token)->postJson("/api/developer/api-keys/{$expired->id}/rotate")->assertStatus(409);
        $this->withToken($token)->postJson("/api/developer/api-keys/{$revoked->id}/rotate")->assertStatus(409);
        $this->assertSame(2, DeveloperApiKey::query()->where('user_id', $user->getKey())->count());
    }

    public function test_user_cannot_rotate_another_users_api_key(): void
    {
        $owner = $this->readyUser();
        $anotherUser = $this->readyUser();
        [$key] = $this->createKey($owner);

        $this->withToken($this->issueToken($anotherUser))
            ->postJson("/api/developer/api-keys/{$key->id}/rotate")
            ->assertNotFound();

        $this->assertDatabaseCount('developer_api_keys', 1);
        $this->assertNull($key->fresh()->revoked_at);
    }


    public function test_suspended_developer_account_cannot_rotate_an_api_key(): void
    {
        $user = $this->readyUser();
        [$key] = $this->createKey($user);
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->firstOrFail();
        $account->forceFill(['status' => DeveloperAccount::STATUS_SUSPENDED])->save();

        $this->withToken($this->issueToken($user))
            ->postJson("/api/developer/api-keys/{$key->id}/rotate")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'developer_access_inactive');

        $this->assertDatabaseCount('developer_api_keys', 1);
    }

    public function test_mainnet_api_key_cannot_be_rotated_after_live_approval_is_absent(): void
    {
        config(['bitcoin.network' => 'main']);
        $user = $this->readyUser();
        [$key] = $this->createKey($user);
        $key->forceFill(['network' => 'main'])->save();

        $this->withToken($this->issueToken($user))
            ->postJson("/api/developer/api-keys/{$key->id}/rotate")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'live_access_not_approved');

        $this->assertDatabaseCount('developer_api_keys', 1);
    }

    public function test_developer_mode_can_be_activated_through_the_user_api(): void
    {
        $user = $this->readyUser(false);
        $this->withToken($this->issueToken($user))
            ->postJson('/api/developer/activate')
            ->assertCreated()
            ->assertJsonPath('data.status', DeveloperAccount::STATUS_ACTIVE);
        $this->assertDatabaseHas('developer_accounts', ['user_id' => $user->getKey(), 'status' => DeveloperAccount::STATUS_ACTIVE]);
        $audit = \App\Models\ActivityLog::query()->where('event', 'developer.account.activated')->latest('id')->firstOrFail();
        $this->assertSame($user->getKey(), $audit->user_id);
        $this->assertNull($audit->metadata['before']);
        $this->assertSame(DeveloperAccount::STATUS_ACTIVE, $audit->metadata['after']['status']);
    }

    public function test_legacy_api_key_creation_always_issues_testnet4_sandbox_credentials(): void
    {
        config(['bitcoin.network' => 'main']);
        $user = $this->readyUser();
        $response = $this->withToken($this->issueToken($user))->postJson('/api/developer/api-keys', [
            'name' => 'Sandbox integration',
            'scopes' => ['wallet:read'],
            'expires_in_days' => 90,
        ])->assertCreated();

        $this->assertSame('testnet4', $response->json('data.network'));
        $this->assertSame('testnet4', $response->json('data.lightning_network'));
        $this->assertDatabaseHas('developer_api_keys', [
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'lightning_network' => 'testnet4',
        ]);
    }
}
