<?php

namespace Tests\Feature;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperNetworkCredentialIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private function setupDeveloper(string $liveStatus = DeveloperAccount::LIVE_NOT_REQUESTED): array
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
            'live_access_status' => $liveStatus,
        ]);
        $app = $account->apps()->create([
            'name' => 'Network isolation test app',
            'status' => DeveloperApp::STATUS_ACTIVE,
        ]);
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return [$user, $app, $token];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bitcoin.network' => 'main',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.networks.testnet4.url' => 'http://127.0.0.1:48332',
            'bitcoin.networks.testnet4.username' => 'sandbox-user',
            'bitcoin.networks.testnet4.password' => 'sandbox-password',
            'bitcoin.networks.main.enabled' => true,
            'bitcoin.networks.main.url' => 'http://127.0.0.1:8332',
            'bitcoin.networks.main.username' => 'live-user',
            'bitcoin.networks.main.password' => 'live-password',
        ]);
    }

    public function test_sandbox_key_is_always_bound_to_testnet4_when_default_network_is_mainnet(): void
    {
        [, $app, $token] = $this->setupDeveloper();

        $response = $this->withToken($token)->postJson("/api/developer/apps/{$app->id}/keys", [
            'name' => 'Sandbox key',
            'network' => 'test',
            'scopes' => ['wallet:read'],
        ])->assertCreated();

        $this->assertSame('testnet4', $response->json('data.network'));
        $this->assertSame('testnet4', $response->json('data.lightning_network'));
        $this->assertSame('testnet4', $app->apiKeys()->latest('id')->value('lightning_network'));
        $this->withToken($token)->getJson("/api/developer/apps/{$app->id}/keys")
            ->assertOk()->assertJsonPath('data.0.lightning_network', 'testnet4');
    }

    public function test_live_key_is_blocked_until_compliance_approval(): void
    {
        [, $app, $token] = $this->setupDeveloper();

        $this->withToken($token)->postJson("/api/developer/apps/{$app->id}/keys", [
            'name' => 'Live key',
            'network' => 'live',
            'scopes' => ['wallet:read'],
        ])->assertForbidden()->assertJsonPath('error.code', 'live_compliance_approval_required');

        $this->assertDatabaseCount('developer_api_keys', 0);
    }

    public function test_approved_live_key_is_separately_bound_to_mainnet(): void
    {
        [, $app, $token] = $this->setupDeveloper(DeveloperAccount::LIVE_APPROVED);

        $response = $this->withToken($token)->postJson("/api/developer/apps/{$app->id}/keys", [
            'name' => 'Live key',
            'network' => 'live',
            'scopes' => ['wallet:read'],
        ])->assertCreated();

        $this->assertSame('main', $response->json('data.network'));
        $this->assertSame('mainnet', $response->json('data.lightning_network'));
        $this->assertSame('mainnet', $app->apiKeys()->latest('id')->value('lightning_network'));
        $this->withToken($token)->getJson("/api/developer/apps/{$app->id}/keys")
            ->assertOk()->assertJsonPath('data.0.lightning_network', 'mainnet');
    }

    public function test_rotated_app_key_response_preserves_both_bitcoin_and_lightning_networks(): void
    {
        [, $app, $token] = $this->setupDeveloper();

        $created = $this->withToken($token)->postJson("/api/developer/apps/{$app->id}/keys", [
            'name' => 'Sandbox rotation key',
            'network' => 'test',
            'scopes' => ['wallet:read'],
        ])->assertCreated();

        $keyId = (int) $created->json('data.id');

        $rotated = $this->withToken($token)
            ->postJson("/api/developer/apps/{$app->id}/keys/{$keyId}/rotate")
            ->assertOk();

        $this->assertSame('testnet4', $rotated->json('data.network'));
        $this->assertSame('testnet4', $rotated->json('data.lightning_network'));

        $this->assertDatabaseHas('developer_api_keys', [
            'id' => $rotated->json('data.id'),
            'network' => 'testnet4',
            'lightning_network' => 'testnet4',
        ]);
    }
}
