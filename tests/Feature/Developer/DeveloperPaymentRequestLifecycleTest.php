<?php

namespace Tests\Feature\Developer;

use App\Models\BitcoinTransaction;
use App\Models\DeveloperAccount;
use App\Models\DeveloperPaymentRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Developer\DeveloperPaymentRequestLifecycleService;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class DeveloperPaymentRequestLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function mockWebhookDispatcher(): void
    {
        $dispatcher = Mockery::mock(
            DeveloperWebhookEventDispatcher::class
        );

        $dispatcher->shouldNotReceive('dispatchPaymentReceived');

        $this->app->instance(
            DeveloperWebhookEventDispatcher::class,
            $dispatcher
        );
    }

    private function createPaymentRequest(
        int $amount = 100000,
        mixed $expiresAt = null
    ): array {
        $user = User::factory()->create();

        $account = DeveloperAccount::create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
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
            'label' => 'Payment request test address',
            'script_pub_key' => '0014' . str_repeat('a', 40),
            'status' => 'active',
            'is_used' => false,
        ]);

        $paymentRequest = DeveloperPaymentRequest::create([
            'uuid' => (string) Str::uuid(),
            'developer_account_id' => $account->id,
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'network' => 'testnet4',
            'amount_sats' => $amount,
            'status' => DeveloperPaymentRequest::STATUS_PENDING,
            'expires_at' => $expiresAt ?? now()->addMinutes(30),
        ]);

        return [
            'user' => $user,
            'account' => $account,
            'wallet' => $wallet,
            'address' => $address,
            'paymentRequest' => $paymentRequest,
        ];
    }

    private function createDeposit(
        array $context,
        int $amount,
        string $status = 'confirmed',
        ?\Illuminate\Support\Carbon $detectedAt = null
    ): BitcoinTransaction {
        $credited = $status === 'credited';

        return BitcoinTransaction::create([
            'wallet_id' => $context['wallet']->id,
            'wallet_address_id' => $context['address']->id,
            'user_id' => $context['user']->getKey(),
            'network' => 'testnet4',
            'txid' => hash('sha256', (string) Str::uuid()),
            'vout' => 0,
            'amount_sats' => $amount,
            'confirmations' => $credited ? 6 : 1,
            'block_hash' => $credited ? str_repeat('d', 64) : null,
            'block_height' => $credited ? 157040 : null,
            'status' => $status,
            'detected_at' => $detectedAt ?? now(),
            'confirmed_at' => $credited ? now() : null,
            'credited_at' => $credited ? now() : null,
            'last_seen_at' => now(),
            'metadata' => [],
        ]);
    }

    public function test_unpaid_request_expires_after_expiry_time(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest(
            100000,
            now()->subMinute()
        );

        app(DeveloperPaymentRequestLifecycleService::class)
            ->syncForPaymentRequest(
                $context['paymentRequest']->id
            );

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_EXPIRED,
            $context['paymentRequest']->fresh()->status
        );

        $this->assertNotNull(
            $context['paymentRequest']->fresh()->expired_at
        );
    }

    public function test_expiry_command_expires_unpaid_request(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest(
            100000,
            now()->subMinute()
        );

        $this->artisan('app:expire-developer-payment-requests', [
            '--limit' => 100,
        ])->assertExitCode(0);

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_EXPIRED,
            $context['paymentRequest']->fresh()->status
        );
    }

    public function test_partial_payment_becomes_underpaid_after_expiry(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest(
            100000,
            now()->subMinute()
        );

        $this->createDeposit(
            $context,
            40000,
            'credited'
        );

        app(DeveloperPaymentRequestLifecycleService::class)
            ->syncForPaymentRequest(
                $context['paymentRequest']->id
            );

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_UNDERPAID,
            $context['paymentRequest']->fresh()->status
        );
    }

    public function test_uncredited_deposit_keeps_expired_request_detected(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest(
            100000,
            now()->subMinute()
        );

        $this->createDeposit(
            $context,
            100000,
            'confirming'
        );

        app(DeveloperPaymentRequestLifecycleService::class)
            ->syncForPaymentRequest(
                $context['paymentRequest']->id
            );

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_DETECTED,
            $context['paymentRequest']->fresh()->status
        );

        $this->assertNotNull(
            $context['paymentRequest']->fresh()->expired_at
        );
    }

    public function test_fully_credited_late_payment_completes_request(): void
    {
        $dispatcher = Mockery::mock(
            DeveloperWebhookEventDispatcher::class
        );

        $dispatcher->shouldReceive('dispatchPaymentReceived')
            ->once()
            ->withArgs(function (
                DeveloperPaymentRequest $request,
                int $amount
            ): bool {
                return $request->status ===
                    DeveloperPaymentRequest::STATUS_COMPLETED
                    && $amount === 100000;
            })
            ->andReturn(1);

        $this->app->instance(
            DeveloperWebhookEventDispatcher::class,
            $dispatcher
        );

        $context = $this->createPaymentRequest(
            100000,
            now()->subHour()
        );

        $this->createDeposit(
            $context,
            100000,
            'credited',
            now()->subMinute()
        );

        $lifecycle = app(
            DeveloperPaymentRequestLifecycleService::class
        );

        $lifecycle->syncForPaymentRequest(
            $context['paymentRequest']->id
        );

        // A repeated sync must not dispatch the event again.
        $lifecycle->syncForPaymentRequest(
            $context['paymentRequest']->id
        );

        $fresh = $context['paymentRequest']->fresh();

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_COMPLETED,
            $fresh->status
        );

        $this->assertNotNull($fresh->completed_at);
        $this->assertNotNull($fresh->payment_received_at);
    }

    public function test_overpayment_is_recorded_without_changing_deposit_amount(): void
    {
        $dispatcher = Mockery::mock(
            DeveloperWebhookEventDispatcher::class
        );

        $dispatcher->shouldReceive('dispatchPaymentReceived')
            ->once()
            ->andReturn(1);

        $this->app->instance(
            DeveloperWebhookEventDispatcher::class,
            $dispatcher
        );

        $context = $this->createPaymentRequest(100000);

        $deposit = $this->createDeposit(
            $context,
            120000,
            'credited'
        );

        app(DeveloperPaymentRequestLifecycleService::class)
            ->syncForPaymentRequest(
                $context['paymentRequest']->id
            );

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_OVERPAID,
            $context['paymentRequest']->fresh()->status
        );

        $this->assertSame(
            120000,
            (int) $deposit->fresh()->amount_sats
        );
    }

    public function test_reorganisation_review_requires_manual_review(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest();

        $this->createDeposit(
            $context,
            100000,
            'reorg_review'
        );

        app(DeveloperPaymentRequestLifecycleService::class)
            ->syncForPaymentRequest(
                $context['paymentRequest']->id
            );

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_REVIEW_REQUIRED,
            $context['paymentRequest']->fresh()->status
        );
    }

    public function test_expiry_command_marks_partial_payment_underpaid(): void
    {
        $this->mockWebhookDispatcher();

        $context = $this->createPaymentRequest(
            100000,
            now()->subMinute()
        );

        $this->createDeposit(
            $context,
            30000,
            'credited'
        );

        $this->artisan('app:expire-developer-payment-requests', [
            '--limit' => 100,
        ])->assertExitCode(0);

        $this->assertSame(
            DeveloperPaymentRequest::STATUS_UNDERPAID,
            $context['paymentRequest']->fresh()->status
        );
    }

    public function test_expiry_command_rejects_invalid_limit(): void
    {
        $this->artisan('app:expire-developer-payment-requests', [
            '--limit' => 0,
        ])->assertExitCode(1);
    }
}
