<?php

namespace Tests\Feature;

use App\Jobs\DeliverDeveloperWebhookJob;
use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Ledger\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeveloperWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_bitcoin_deposit_creates_and_queues_webhook_delivery(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $account = DeveloperAccount::create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        $webhook = DeveloperWebhook::create([
            'developer_account_id' => $account->id,
            'name' => 'Test deposit webhook',
            'url' => 'https://hooks.example.com/afrik',
            'network' => DeveloperWebhook::NETWORK_TEST,
            'signing_secret' => 'whsec_test_example_secret',
            'events' => [
                'wallet.deposit.confirmed',
            ],
            'is_active' => true,
        ]);

        $wallet = Wallet::create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $address = WalletAddress::create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1q' . strtolower(
                fake()->unique()->bothify('??????????????????????????????????')
            ),
            'network' => 'testnet4',
            'address_type' => 'bech32',
            'label' => 'Webhook integration test address',
            'script_pub_key' => '0014' . str_repeat('a', 40),
            'status' => 'active',
            'is_used' => false,
        ]);

        $deposit = BitcoinTransaction::create([
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'user_id' => $user->getKey(),
            'network' => 'testnet4',
            'txid' => str_repeat('c', 64),
            'vout' => 0,
            'amount_sats' => 150000,
            'confirmations' => 6,
            'block_hash' => str_repeat('d', 64),
            'block_height' => 157040,
            'status' => 'confirmed',
            'detected_at' => now(),
            'confirmed_at' => now(),
            'last_seen_at' => now(),
            'metadata' => [],
        ]);

        // Credit the confirmed deposit.
        $result = app(LedgerService::class)
            ->creditBitcoinDeposit($deposit);

        $this->assertTrue($result);

        $deposit->refresh();

        $this->assertSame('credited', $deposit->status);
        $this->assertNotNull($deposit->credited_at);

        // Confirm that a webhook delivery was created.
        $this->assertDatabaseHas('developer_webhook_deliveries', [
            'webhook_id' => $webhook->id,
            'event_type' => 'wallet.deposit.confirmed',
            'network' => DeveloperWebhook::NETWORK_TEST,
            'webhook_url' => $webhook->url,
            'status' => DeveloperWebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 5,
        ]);

        $delivery = DeveloperWebhookDelivery::query()
            ->where('webhook_id', $webhook->id)
            ->firstOrFail();

        // Validate the event envelope.
        $this->assertSame(
            'wallet.deposit.confirmed',
            $delivery->payload['type']
        );

        $this->assertSame(
            $delivery->event_id,
            $delivery->payload['id']
        );

        $this->assertFalse(
            $delivery->payload['livemode']
        );

        // Validate the Bitcoin deposit details.
        $object = $delivery->payload['data']['object'];

        $this->assertSame(
            (string) $deposit->id,
            $object['id']
        );

        $this->assertSame(
            $deposit->txid,
            $object['txid']
        );

        $this->assertSame(
            $deposit->vout,
            $object['vout']
        );

        $this->assertSame(
            $deposit->amount_sats,
            $object['amount_sats']
        );

        $this->assertSame(
            'testnet4',
            $object['network']
        );

        $this->assertSame(
            6,
            $object['confirmations']
        );

        $this->assertNotNull($object['credited_at']);

        // The job must be dispatched after the ledger transaction commits.
        Queue::assertPushed(
            DeliverDeveloperWebhookJob::class,
            function (DeliverDeveloperWebhookJob $job) use ($delivery): bool {
                return $job->deliveryId === $delivery->id;
            }
        );

        Queue::assertPushedTimes(
            DeliverDeveloperWebhookJob::class,
            1
        );

        // Reprocessing the same deposit must not create another delivery.
        $duplicateResult = app(LedgerService::class)
            ->creditBitcoinDeposit($deposit->fresh());

        $this->assertFalse($duplicateResult);

        $this->assertSame(
            1,
            DeveloperWebhookDelivery::query()
                ->where('webhook_id', $webhook->id)
                ->where('event_type', 'wallet.deposit.confirmed')
                ->count()
        );

        Queue::assertPushedTimes(
            DeliverDeveloperWebhookJob::class,
            1
        );
    }
}
