<?php

namespace Tests\Feature\Phase11;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperApiRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperMonitoringApiJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_developer_api_requests_are_logged_and_exposed_through_usage_and_request_history_endpoints(): void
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

        $prefix = 'afrik_test_'.strtolower(Str::random(16));
        $secret = Str::random(64);
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Phase 11 monitoring key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => 'testnet4',
            'lightning_network' => 'testnet',
            'scopes' => ['requests:read', 'usage:read'],
            'expires_at' => now()->addDays(30),
        ]);
        $plainTextKey = $prefix.'.'.$secret;

        $identity = $this->withToken($plainTextKey)->getJson('/api/v1/me')->assertOk();
        $this->assertNotEmpty($identity->headers->get('X-Request-ID'));
        $this->assertDatabaseHas('developer_api_requests', [
            'user_id' => $user->getKey(),
            'api_key_id' => $key->id,
            'route' => 'api/v1/me',
            'status_code' => 200,
        ]);

        $history = $this->withToken($plainTextKey)
            ->getJson('/api/v1/requests?status=success&method=GET')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(1, $history->json('pagination.total'));
        $this->assertSame('api/v1/me', $history->json('data.0.route'));

        $usage = $this->withToken($plainTextKey)
            ->getJson('/api/v1/usage')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(2, $usage->json('summary.total_requests'));
        $this->assertGreaterThanOrEqual(2, $usage->json('summary.successful_requests'));

        $this->assertSame(3, DeveloperApiRequest::query()
            ->where('user_id', $user->getKey())
            ->where('api_key_id', $key->id)
            ->count());
    }

    public function test_two_developer_apps_can_have_separate_test_keys_and_scoped_request_logs(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(),
        ]);
        $account = DeveloperAccount::query()->create([
            'user_id' => $user->getKey(), 'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(), 'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();

        $firstApp = $this->withToken($token)->postJson('/api/developer/apps', ['name' => 'Phase 11 Storefront'])->assertCreated()->json('data.id');
        $secondApp = $this->withToken($token)->postJson('/api/developer/apps', ['name' => 'Phase 11 Mobile'])->assertCreated()->json('data.id');
        $this->assertNotSame($firstApp, $secondApp);

        $firstResponse = $this->withToken($token)->postJson('/api/developer/apps/'.$firstApp.'/keys', [
            'name' => 'Storefront test key', 'network' => 'test', 'scopes' => ['wallet:read', 'requests:read'],
        ])->assertCreated();
        $secondResponse = $this->withToken($token)->postJson('/api/developer/apps/'.$secondApp.'/keys', [
            'name' => 'Mobile test key', 'network' => 'test', 'scopes' => ['wallet:read', 'requests:read'],
        ])->assertCreated();

        $firstSecret = $firstResponse->json('data.secret_key');
        $secondSecret = $secondResponse->json('data.secret_key');
        $this->assertNotSame($firstSecret, $secondSecret);

        $this->withToken($firstSecret)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.app.id', $firstApp);
        $this->withToken($secondSecret)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.app.id', $secondApp);

        $firstKey = DeveloperApiKey::query()->where('developer_app_id', $firstApp)->firstOrFail();
        $secondKey = DeveloperApiKey::query()->where('developer_app_id', $secondApp)->firstOrFail();
        // App keys requested with network=test are sandbox credentials,
        // independent of AFRIK's production Mainnet default.
        $this->assertSame('testnet4', $firstKey->network);
        $this->assertSame('testnet4', $secondKey->network);
        $this->assertSame('testnet4', $firstKey->lightning_network);
        $this->assertSame('testnet4', $secondKey->lightning_network);
        $this->assertSame($firstKey->network, $secondKey->network);
        $this->assertDatabaseHas('developer_api_requests', ['api_key_id' => $firstKey->id, 'route' => 'api/v1/me']);
        $this->assertDatabaseHas('developer_api_requests', ['api_key_id' => $secondKey->id, 'route' => 'api/v1/me']);
    }

    public function test_developer_request_history_and_usage_are_isolated_to_the_presented_api_key(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(),
        ]);
        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(), 'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(), 'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        [$firstKey, $firstSecret] = $this->createKey($user, 'first');
        [$secondKey, $secondSecret] = $this->createKey($user, 'second');

        $this->withToken($firstSecret)->getJson('/api/v1/me')->assertOk();
        $this->withToken($secondSecret)->getJson('/api/v1/me')->assertOk();

        $this->withToken($firstSecret)->getJson('/api/v1/requests')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.api_key_id', $firstKey->id);
        $this->withToken($secondSecret)->getJson('/api/v1/requests')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.api_key_id', $secondKey->id);
    }

    private function createKey(User $user, string $label): array
    {
        $prefix = 'afrik_test_'.strtolower(Str::random(16));
        $secret = Str::random(64);
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(), 'name' => 'Phase 11 '.$label,
            'key_prefix' => $prefix, 'secret_hash' => hash('sha256', $secret),
            'network' => 'testnet4', 'lightning_network' => 'testnet',
            'scopes' => ['requests:read', 'usage:read'], 'expires_at' => now()->addDays(30),
        ]);

        return [$key, $prefix.'.'.$secret];
    }
}
