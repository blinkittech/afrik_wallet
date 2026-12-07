<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperApiKeyCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sandbox_developer_mode_can_be_activated_from_artisan(): void
    {
        $user = User::factory()->create();

        $this->artisan('afrik:developer:activate', [
            'user_id' => $user->getKey(),
        ])->assertExitCode(0);

        $this->assertDatabaseHas('developer_accounts', [
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);
    }

    public function test_sandbox_api_key_can_be_created_with_mobile_money_scopes(): void
    {
        config(['bitcoin.network' => 'testnet4']);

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

        $this->artisan('afrik:developer-key:create', [
            'user_id' => $user->getKey(),
            'name' => 'Sandbox integration',
            'scopes' => [
                'wallet:read',
                'mobile_money:quote',
                'mobile_money:read',
                'mobile_money:authorize',
            ],
            '--expires' => 90,
        ])
            ->expectsOutputToContain('Developer API key created.')
            ->expectsOutputToContain('Secret API key: afrik_test_sk_')
            ->assertExitCode(0);

        $key = DeveloperApiKey::query()->where('user_id', $user->getKey())->firstOrFail();

        $this->assertSame('testnet4', $key->network);
        $this->assertSame([
            'wallet:read',
            'mobile_money:quote',
            'mobile_money:read',
            'mobile_money:authorize',
        ], $key->scopes);
        $this->assertSame(64, strlen($key->secret_hash));
        $this->assertStringNotContainsString('.', $key->secret_hash);
    }

    public function test_api_key_can_be_revoked_without_deleting_its_record(): void
    {
        $user = User::factory()->create();

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Revocation test',
            'key_prefix' => 'afrik_test_sk_example',
            'secret_hash' => hash('sha256', 'test-secret'),
            'network' => 'testnet4',
            'scopes' => ['wallet:read'],
            'expires_at' => now()->addDays(90),
        ]);

        $this->artisan('afrik:developer-key:revoke', [
            'api_key_id' => $key->id,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertNotNull($key->fresh()->revoked_at);
        $this->assertDatabaseHas('developer_api_keys', ['id' => $key->id]);
    }
}
