<?php

namespace Tests\Feature;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a user who satisfies the AFRIK Developer API
     * authentication and eligibility requirements.
     */
    private function readyUser(): User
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

        return $user;
    }

    /**
     * Create an API key and return its model and plaintext token.
     */
    private function createKey(
        User $user,
        array $scopes = [
            'wallet:read',
            'wallet:receive',
            'transactions:read',
        ]
    ): array {
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $secret = bin2hex(random_bytes(32));

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Feature test key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => config('bitcoin.network', 'testnet4'),
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix . '.' . $secret];
    }

    public function test_api_rejects_a_missing_or_invalid_key(): void
    {
        $this->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_api_key');

        $this->withToken('not-a-valid-key')
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }

    public function test_valid_key_can_read_its_account_context(): void
    {
        $user = $this->readyUser();

        [$key, $plainTextKey] = $this->createKey($user);

        /*
         * Diagnostic checks.
         *
         * These assertions verify the API key before the request reaches
         * the middleware. They will identify which authentication condition
         * is failing.
         */
        $freshKey = $key->fresh();

        $this->assertNotEmpty($plainTextKey);

        $this->assertStringContainsString(
            '.',
            $plainTextKey,
            'The API key does not contain the expected prefix separator.'
        );

        [$prefix, $secret] = explode('.', $plainTextKey, 2);

        $this->assertSame(
            $key->key_prefix,
            $prefix,
            'The supplied API key prefix does not match the stored prefix.'
        );

        $this->assertSame(
            hash('sha256', $secret),
            $freshKey->secret_hash,
            'The stored API key hash does not match the supplied secret.'
        );

        $this->assertSame(
            config('bitcoin.network'),
            $freshKey->network,
            'The API key network does not match the configured Bitcoin network.'
        );

        $this->assertTrue(
            $freshKey->isUsable(),
            'The API key is not considered usable.'
        );

        $this->assertNotNull(
            $freshKey->user,
            'The API key cannot resolve its associated user through the UUID relationship.'
        );

        $this->assertSame(
            $user->getKey(),
            $freshKey->user->getKey(),
            'The API key resolves to an unexpected user.'
        );

        /*
         * Actual API authentication request.
         */
        $this->withToken($plainTextKey)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->getKey())
            ->assertJsonPath('data.api_key_prefix', $key->key_prefix);
    }

    public function test_api_key_cannot_use_an_endpoint_outside_its_scopes(): void
    {
        $user = $this->readyUser();

        [, $plainTextKey] = $this->createKey(
            $user,
            ['wallet:read']
        );

        $this->withToken($plainTextKey)
            ->postJson('/api/v1/wallet/address')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_revoked_api_key_is_rejected(): void
    {
        $user = $this->readyUser();

        [$key, $plainTextKey] = $this->createKey($user);

        $key->forceFill([
            'revoked_at' => now(),
        ])->save();

        $this->withToken($plainTextKey)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }
}
