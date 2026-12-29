<?php

namespace Tests\Feature\Middleware\Collections;

use App\Middleware\Payments\Collections\BitcoinCollectionFeeSettlementService;
use App\Middleware\Payments\Collections\BitcoinCollectionLifecycleService;
use App\Models\BitcoinCollectionSession;
use App\Models\LedgerAccount;
use App\Models\BitcoinTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class BitcoinCollectionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_late_full_payment_is_held_for_review_and_does_not_emit_merchant_paid_webhook(): void
    {
        $owner = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $owner->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        LedgerAccount::query()->create([
            'user_id' => $owner->getKey(),
            'wallet_id' => $wallet->id,
            'code' => sprintf('BTC:USER:%s:main', $owner->getKey()),
            'name' => 'User BTC liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $address = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'bc1q' . strtolower(Str::random(38)),
            'network' => 'main',
            'address_type' => 'bech32',
            'label' => 'Late collection test',
            'script_pub_key' => '0014' . str_repeat('b', 40),
            'status' => 'active',
            'is_used' => false,
        ]);
        $session = BitcoinCollectionSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'owner_user_id' => $owner->getKey(),
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'network' => 'main',
            'source' => 'woocommerce',
            'currency' => 'USD',
            'requested_amount_minor' => 10000,
            'fee_amount_minor' => 100,
            'total_amount_minor' => 10100,
            'currency_exponent' => 2,
            'fiat_rate_milli' => 1000,
            'fiat_rate_source' => 'test',
            'btc_usd_rate' => '100000.00000000',
            'requested_amount_sats' => 10000,
            'fee_amount_sats' => 100,
            'total_amount_sats' => 10100,
            'fee_rate_bps' => 100,
            'status' => BitcoinCollectionSession::STATUS_PENDING,
            'idempotency_key' => 'late-test-' . Str::random(12),
            'request_hash' => hash('sha256', Str::uuid()->toString()),
            'expires_at' => now()->subMinute(),
        ]);
        $deposit = BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'user_id' => $owner->getKey(),
            'network' => 'main',
            'txid' => hash('sha256', Str::uuid()->toString()),
            'vout' => 0,
            'amount_sats' => 10100,
            'confirmations' => 6,
            'block_hash' => str_repeat('c', 64),
            'block_height' => 900000,
            'status' => 'credited',
            'detected_at' => now(),
            'confirmed_at' => now(),
            'credited_at' => now(),
            'last_seen_at' => now(),
            'metadata' => [],
        ]);

        $fees = app(BitcoinCollectionFeeSettlementService::class);
        $webhooks = Mockery::mock(DeveloperWebhookEventDispatcher::class);
        $webhooks->shouldNotReceive('dispatchCollectionReceived');

        $lifecycle = new BitcoinCollectionLifecycleService($fees, $webhooks);
        $lifecycle->syncForDeposit($deposit);

        $this->assertSame(BitcoinCollectionSession::STATUS_REVIEW_REQUIRED, $session->fresh()->status);
    }

    public function test_administrator_approval_releases_a_late_woocommerce_payment_webhook(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $owner->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        LedgerAccount::query()->create([
            'user_id' => $owner->getKey(),
            'wallet_id' => $wallet->id,
            'code' => sprintf('BTC:USER:%s:main', $owner->getKey()),
            'name' => 'User BTC liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $address = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'bc1q' . strtolower(Str::random(38)),
            'network' => 'main',
            'address_type' => 'bech32',
            'label' => 'Late collection approval test',
            'script_pub_key' => '0014' . str_repeat('d', 40),
            'status' => 'active',
            'is_used' => false,
        ]);
        $session = BitcoinCollectionSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'owner_user_id' => $owner->getKey(),
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'network' => 'main',
            'source' => 'woocommerce',
            'currency' => 'USD',
            'requested_amount_minor' => 10000,
            'fee_amount_minor' => 100,
            'total_amount_minor' => 10100,
            'currency_exponent' => 2,
            'fiat_rate_milli' => 1000,
            'fiat_rate_source' => 'test',
            'btc_usd_rate' => '100000.00000000',
            'requested_amount_sats' => 10000,
            'fee_amount_sats' => 100,
            'total_amount_sats' => 10100,
            'fee_rate_bps' => 100,
            'status' => BitcoinCollectionSession::STATUS_REVIEW_REQUIRED,
            'idempotency_key' => 'late-approve-' . Str::random(12),
            'request_hash' => hash('sha256', Str::uuid()->toString()),
            'expires_at' => now()->subMinute(),
            'first_payment_detected_at' => now(),
        ]);
        $deposit = BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'user_id' => $owner->getKey(),
            'network' => 'main',
            'txid' => hash('sha256', Str::uuid()->toString()),
            'vout' => 0,
            'amount_sats' => 10100,
            'confirmations' => 6,
            'block_hash' => str_repeat('e', 64),
            'block_height' => 900001,
            'status' => 'credited',
            'detected_at' => now(),
            'confirmed_at' => now(),
            'credited_at' => now(),
            'last_seen_at' => now(),
            'metadata' => [],
        ]);

        $fees = app(BitcoinCollectionFeeSettlementService::class);
        $webhooks = Mockery::mock(DeveloperWebhookEventDispatcher::class);
        $webhooks->shouldReceive('dispatchCollectionReceived')->once()->with(Mockery::type(BitcoinCollectionSession::class), 10100)->andReturn(1);
        $lifecycle = new BitcoinCollectionLifecycleService($fees, $webhooks);

        $lifecycle->approveLatePayment($session->uuid, $reviewer, 'Verified late transaction and approved merchant settlement.');

        $approved = $session->fresh();
        $this->assertSame(BitcoinCollectionSession::STATUS_COMPLETED, $approved->status);
        $this->assertSame($reviewer->getKey(), $approved->reviewed_by);
        $this->assertSame('Verified late transaction and approved merchant settlement.', $approved->review_note);
        $this->assertNotNull($approved->reviewed_at);
    }

}
