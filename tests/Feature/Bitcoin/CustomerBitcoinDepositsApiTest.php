<?php

namespace Tests\Feature\Bitcoin;

use App\Models\BitcoinTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerBitcoinDepositsApiTest extends TestCase
{
    use RefreshDatabase;

    private function readyUser(): array
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);

        $plainToken = 'customer-deposits-' . bin2hex(random_bytes(12));
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->addHour(),
        ])->save();

        return [$user, $plainToken];
    }

    private function createDeposit(User $user, array $attributes = []): BitcoinTransaction
    {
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

    public function test_customer_can_list_their_layer_one_deposits(): void
    {
        [$user, $token] = $this->readyUser();
        $deposit = $this->createDeposit($user);
        $this->createDeposit(User::factory()->create());

        $this->withToken($token)
            ->getJson('/api/bitcoin/deposits')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $deposit->id)
            ->assertJsonPath('data.0.amount_btc', '0.00150000')
            ->assertJsonPath('data.0.status', 'credited');
    }

    public function test_customer_can_retrieve_an_individual_deposit(): void
    {
        [$user, $token] = $this->readyUser();
        $deposit = $this->createDeposit($user, [
            'status' => 'confirmed',
            'credited_at' => null,
        ]);

        $this->withToken($token)
            ->getJson('/api/bitcoin/deposits/' . $deposit->id)
            ->assertOk()
            ->assertJsonPath('data.id', $deposit->id)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.credited_at', null);
    }

    public function test_customer_cannot_read_another_users_or_another_network_deposit(): void
    {
        [$user, $token] = $this->readyUser();
        $otherUserDeposit = $this->createDeposit(User::factory()->create());
        $otherNetwork = config('bitcoin.network') === 'main' ? 'testnet4' : 'main';
        $otherNetworkDeposit = $this->createDeposit($user, ['network' => $otherNetwork]);

        $this->withToken($token)
            ->getJson('/api/bitcoin/deposits/' . $otherUserDeposit->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'deposit_not_found');

        $this->getJson('/api/bitcoin/deposits/' . $otherNetworkDeposit->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'deposit_not_found');
    }

    public function test_customer_deposit_list_supports_status_filter_and_pagination(): void
    {
        [$user, $token] = $this->readyUser();
        $this->createDeposit($user, ['status' => 'credited']);
        $confirmed = $this->createDeposit($user, [
            'status' => 'confirmed',
            'credited_at' => null,
            'detected_at' => now()->subMinute(),
        ]);
        $this->createDeposit($user, [
            'status' => 'confirmed',
            'credited_at' => null,
            'detected_at' => now()->subMinutes(5),
        ]);

        $this->withToken($token)
            ->getJson('/api/bitcoin/deposits?status=confirmed&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $confirmed->id);
    }
}
