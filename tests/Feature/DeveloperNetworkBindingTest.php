<?php

namespace Tests\Feature;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperNetworkBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_testnet4_key_remains_usable_when_default_customer_network_is_mainnet(): void
    {
        config(['bitcoin.network' => 'main']);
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

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Testnet sandbox key',
            'key_prefix' => 'afrik_test_sk_networkbinding',
            'publishable_key' => 'afrik_test_pk_networkbinding',
            'secret_hash' => hash('sha256', 'test-secret'),
            'network' => 'testnet4',
            'scopes' => ['wallet:read'],
            'expires_at' => now()->addDay(),
        ]);

        $this->assertTrue($key->isUsable());
    }

    public function test_unknown_network_keys_are_not_usable(): void
    {
        $user = User::factory()->create();
        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Invalid network key',
            'key_prefix' => 'afrik_test_sk_invalidnetwork',
            'publishable_key' => 'afrik_test_pk_invalidnetwork',
            'secret_hash' => hash('sha256', 'test-secret'),
            'network' => 'regtest',
            'scopes' => ['wallet:read'],
            'expires_at' => now()->addDay(),
        ]);

        $this->assertFalse($key->isUsable());
    }
}
