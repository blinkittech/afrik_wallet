<?php

namespace Tests\Feature\Admin;

use App\Models\DeveloperEnvironmentConfiguration;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Services\Developer\DeveloperEnvironmentConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperEnvironmentConfigurationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_inspect_developer_environment_readiness_without_receiving_node_secrets(): void
    {
        $admin = $this->admin();
        config(['bitcoin.networks.testnet4' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:48332', 'username' => 'rpc-user', 'password' => 'rpc-password', 'wallet' => 'dev-testnet4',
        ]]);

        $this->withToken($this->issueToken($admin))->getJson('/api/admin/developer-environments')
            ->assertOk()
            ->assertJsonPath('data.environments.0.environment', 'sandbox')
            ->assertJsonPath('data.environments.0.network', 'testnet4')
            ->assertJsonPath('data.environments.0.rpc_configured', true)
            ->assertJsonPath('data.security.network_binding_is_immutable', true)
            ->assertJsonPath('data.security.secrets_exposed', false)
            ->assertDontSee('rpc-password')
            ->assertDontSee('rpc-user');
    }

    public function test_admin_can_disable_a_developer_environment_and_key_issuance_readiness_reflects_it(): void
    {
        $admin = $this->admin();
        config(['bitcoin.networks.testnet4' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:48332', 'username' => 'rpc-user', 'password' => 'rpc-password',
        ]]);

        $this->withToken($this->issueToken($admin))->putJson('/api/admin/developer-environments/sandbox', [
            'enabled' => false,
            'reason' => 'Temporarily disable sandbox credential issuance during Testnet4 maintenance.',
        ])->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.enabled', false);

        $this->assertDatabaseHas('developer_environment_configurations', ['environment' => 'sandbox', 'enabled' => false, 'changed_by' => $admin->getKey()]);
        $this->assertFalse(app(DeveloperEnvironmentConfigurationService::class)->isAvailable('sandbox'));
    }

    public function test_admin_cannot_enable_a_developer_environment_without_its_network_profile(): void
    {
        $admin = $this->admin();
        config(['bitcoin.networks.main' => ['enabled' => false, 'url' => null, 'username' => null, 'password' => null]]);

        $this->withToken($this->issueToken($admin))->putJson('/api/admin/developer-environments/live', [
            'enabled' => true,
            'reason' => 'Attempt to enable live developer credentials before Mainnet RPC is configured.',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'developer_network_not_ready');
    }

    public function test_admin_network_diagnostic_verifies_the_exact_required_chain(): void
    {
        $admin = $this->admin();
        config(['bitcoin.networks.testnet4' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:48332', 'username' => 'rpc-user', 'password' => 'rpc-password', 'timeout' => 5,
        ]]);
        Http::fake(['127.0.0.1:48332/*' => Http::response(['result' => ['chain' => 'testnet4', 'blocks' => 100, 'headers' => 100], 'error' => null], 200)]);

        $this->withToken($this->issueToken($admin))->postJson('/api/admin/developer-environments/sandbox/test', ['reason' => 'Verify the sandbox Bitcoin RPC chain before issuing Testnet4 developer keys.'])
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.chain_verified', true)
            ->assertJsonPath('data.network', 'testnet4');
    }


    public function test_disabling_an_environment_blocks_existing_developer_api_keys_immediately(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'two_factor_enabled_at' => now(),
        ]);
        DeveloperAccount::query()->create(['user_id' => $user->getKey(), 'status' => DeveloperAccount::STATUS_ACTIVE, 'activated_at' => now()]);
        config(['bitcoin.networks.testnet4' => [
            'enabled' => true, 'url' => 'http://127.0.0.1:48332', 'username' => 'rpc-user', 'password' => 'rpc-password',
        ]]);
        DeveloperEnvironmentConfiguration::query()->where('environment', 'sandbox')->update(['enabled' => false]);
        $secret = bin2hex(random_bytes(32));
        DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(), 'name' => 'Existing sandbox key',
            'key_prefix' => 'afrik_test_sk_existing', 'publishable_key' => 'afrik_test_pk_existing',
            'secret_hash' => hash('sha256', $secret), 'network' => 'testnet4',
            'lightning_network' => 'testnet4', 'scopes' => ['wallet:read'], 'expires_at' => now()->addDays(30),
        ]);

        $this->withHeader('Authorization', 'Bearer afrik_test_sk_existing.'.$secret)
            ->getJson('/api/v1/me')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'developer_environment_unavailable');
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
