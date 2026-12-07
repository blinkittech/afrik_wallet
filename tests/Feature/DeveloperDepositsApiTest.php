<?php

namespace Tests\Feature;

use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperDepositsApiTest extends TestCase
{
    use RefreshDatabase;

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

    private function createKey(
        User $user,
        array $scopes = ['deposits:read']
    ): array {
        $prefix = 'afrik_test_' . strtoupper(bin2hex(random_bytes(6)));
        $secret = bin2hex(random_bytes(32));

        $key = DeveloperApiKey::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'Deposits API test key',
            'key_prefix' => $prefix,
            'secret_hash' => hash('sha256', $secret),
            'network' => config('bitcoin.network', 'testnet4'),
            'scopes' => $scopes,
            'expires_at' => now()->addDays(90),
        ]);

        return [$key, $prefix . '.' . $secret];
    }

    private function createDeposit(
        User $user,
        array $attributes = []
    ): BitcoinTransaction {
        return BitcoinTransaction::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => null,
            'wallet_address_id' => null,
            'network' => config('bitcoin.network', 'testnet4'),
            'txid' => bin2hex(random_bytes(32)),
            'vout' => 0,
            'amount_sats' => 150000,
            'confirmations' => 1,
            'status' => 'credited',
            'detected_at' => now()->subMinutes(5),
            'confirmed_at' => now()->subMinutes(2),
            'credited_at' => now(),
        ], $attributes));
    }

    public function test_user_can_list_their_deposits(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $deposit = $this->createDeposit($user);

        $this->withToken($token)
            ->getJson('/api/v1/deposits')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $deposit->id)
            ->assertJsonPath('data.0.amount_sats', 150000)
            ->assertJsonPath('data.0.amount_btc', '0.00150000')
            ->assertJsonPath('data.0.status', 'credited');
    }

    public function test_user_can_retrieve_an_individual_deposit(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $deposit = $this->createDeposit($user, [
            'status' => 'confirmed',
            'credited_at' => null,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits/' . $deposit->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $deposit->id)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.credited_at', null);
    }

    public function test_user_cannot_retrieve_another_users_deposit(): void
    {
        $owner = $this->readyUser();
        $anotherUser = $this->readyUser();

        [, $token] = $this->createKey($anotherUser);

        $deposit = $this->createDeposit($owner);

        $this->withToken($token)
            ->getJson('/api/v1/deposits/' . $deposit->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'deposit_not_found');
    }

    public function test_user_cannot_retrieve_deposit_from_another_network(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $otherNetwork = config('bitcoin.network') === 'main'
            ? 'testnet4'
            : 'main';

        $deposit = $this->createDeposit($user, [
            'network' => $otherNetwork,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits/' . $deposit->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'deposit_not_found');
    }

    public function test_deposit_listing_is_restricted_to_the_api_key_network(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->createDeposit($user);

        $otherNetwork = config('bitcoin.network') === 'main'
            ? 'testnet4'
            : 'main';

        $this->createDeposit($user, [
            'network' => $otherNetwork,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_deposit_listing_can_be_filtered_by_status(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->createDeposit($user, [
            'status' => 'credited',
        ]);

        $confirmed = $this->createDeposit($user, [
            'status' => 'confirmed',
            'credited_at' => null,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits?status=confirmed')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $confirmed->id)
            ->assertJsonPath('data.0.status', 'confirmed');
    }

    public function test_deposit_listing_supports_pagination(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $this->createDeposit($user);
        $this->createDeposit($user);
        $this->createDeposit($user);

        $this->withToken($token)
            ->getJson('/api/v1/deposits?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonCount(2, 'data');
    }

    public function test_api_key_without_deposits_scope_is_rejected(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user, [
            'wallet:read',
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath('error.required_scope', 'deposits:read');
    }

    public function test_orphaned_and_reorg_review_deposits_keep_their_status(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $orphaned = $this->createDeposit($user, [
            'status' => 'orphaned',
            'credited_at' => null,
        ]);

        $review = $this->createDeposit($user, [
            'status' => 'reorg_review',
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/deposits')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $orphaned->id,
                'status' => 'orphaned',
            ])
            ->assertJsonFragment([
                'id' => $review->id,
                'status' => 'reorg_review',
            ]);
    }

    public function test_deposit_response_does_not_expose_internal_metadata(): void
    {
        $user = $this->readyUser();

        [, $token] = $this->createKey($user);

        $deposit = $this->createDeposit($user, [
            'metadata' => [
                'internal_reference' => 'private-value',
            ],
        ]);

        $response = $this->withToken($token)
            ->getJson('/api/v1/deposits/' . $deposit->id);

        $response->assertOk();

        $this->assertArrayNotHasKey(
            'metadata',
            $response->json('data')
        );
    }
}
