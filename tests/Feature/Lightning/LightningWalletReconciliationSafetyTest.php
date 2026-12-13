<?php

namespace Tests\Feature\Lightning;

use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Ledger\LedgerService;
use App\Services\Lightning\LightningWalletService;
use App\Services\Lightning\LndRestClient;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class LightningWalletReconciliationSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_authorization_is_marked_expired_without_touching_in_flight_payments(): void
    {
        [$user, $wallet] = $this->wallet();
        $expired = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->subMinute(),
            'expires_at' => now()->addHour(),
        ]);
        $inFlight = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_IN_FLIGHT,
            'authorized_at' => now()->subMinute(),
            'reserved_at' => now()->subMinute(),
            'total_debit_sats' => 10100,
            'challenge_expires_at' => now()->subMinute(),
            'expires_at' => now()->addHour(),
        ]);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($inFlight->payment_hash)->andReturn([
            'status' => 'IN_FLIGHT',
            'payment_hash' => $inFlight->payment_hash,
        ]);
        $lnd->shouldNotReceive('sendPayment');

        $service = $this->service($lnd);
        $this->assertSame(2, $service->reconcile(50));

        $this->assertSame(LightningPayment::STATUS_EXPIRED, $expired->fresh()->status);
        $this->assertSame(LightningPayment::STATUS_IN_FLIGHT, $inFlight->fresh()->status);
        $this->assertSame(1, LightningPayment::query()->reservingBalance()->count());
    }

    public function test_unknown_payment_remains_reserved_when_lnd_tracking_is_unavailable_and_is_never_resent(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_UNKNOWN,
            'authorized_at' => now()->subMinutes(2),
            'reserved_at' => now()->subMinutes(2),
            'total_debit_sats' => 10100,
        ]);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($payment->payment_hash)
            ->andThrow(new RuntimeException('LND tracking timed out.'));
        $lnd->shouldNotReceive('sendPayment');

        $this->assertSame(0, $this->service($lnd)->reconcile(50));

        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->reservation_released_at);
        $this->assertSame(1, LightningPayment::query()->reservingBalance()->count());
    }

    public function test_confirmed_lnd_failure_releases_the_reservation(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_UNKNOWN,
            'authorized_at' => now()->subMinutes(2),
            'reserved_at' => now()->subMinutes(2),
            'total_debit_sats' => 10100,
        ]);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($payment->payment_hash)->andReturn([
            'status' => 'FAILED',
            'payment_hash' => $payment->payment_hash,
        ]);

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once()->with(
            'lightning.wallet.payment_failed',
            Mockery::type(User::class),
            Mockery::type('string'),
            Mockery::type('array')
        );

        $service = $this->service($lnd, $activity);
        $this->assertSame(1, $service->reconcile(50));

        $this->assertSame(LightningPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->reservation_released_at);
        $this->assertSame(0, LightningPayment::query()->reservingBalance()->count());
    }

    public function test_successful_payment_uses_lnd_actual_fee_and_posts_ledger_once(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_UNKNOWN,
            'authorized_at' => now()->subMinutes(2),
            'reserved_at' => now()->subMinutes(2),
            'total_debit_sats' => 10100,
        ]);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($payment->payment_hash)->andReturn([
            'status' => 'SUCCEEDED',
            'payment_hash' => $payment->payment_hash,
            'value_sat' => '10000',
            'fee_sat' => '7',
        ]);

        $ledger = Mockery::mock(LedgerService::class);
        $ledger->shouldReceive('debitLightningWalletPayment')->once()->andReturnUsing(
            function (LightningPayment $record): bool {
                $record->forceFill(['ledger_posted_at' => now()])->save();
                return true;
            }
        );

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once()->with(
            'lightning.wallet.payment_settled',
            Mockery::type(User::class),
            Mockery::type('string'),
            Mockery::type('array')
        );

        $service = $this->service($lnd, $activity, $ledger);
        $this->assertSame(1, $service->reconcile(50));

        $fresh = $payment->fresh();
        $this->assertSame(LightningPayment::STATUS_SUCCEEDED, $fresh->status);
        $this->assertSame(7, $fresh->fee_sats);
        $this->assertSame(10007, $fresh->total_debit_sats);
        $this->assertNotNull($fresh->ledger_posted_at);
        $this->assertSame(0, LightningPayment::query()->reservingBalance()->count());
    }

    public function test_success_response_outside_authorized_fee_limit_stays_unknown_and_reserved(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_UNKNOWN,
            'authorized_at' => now()->subMinutes(2),
            'reserved_at' => now()->subMinutes(2),
            'total_debit_sats' => 10100,
        ]);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($payment->payment_hash)->andReturn([
            'status' => 'SUCCEEDED',
            'payment_hash' => $payment->payment_hash,
            'value_sat' => '10000',
            'fee_sat' => '101',
        ]);
        $ledger = Mockery::mock(LedgerService::class);
        $ledger->shouldNotReceive('debitLightningWalletPayment');

        $this->assertSame(1, $this->service($lnd, null, $ledger)->reconcile(50));

        $fresh = $payment->fresh();
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $fresh->status);
        $this->assertNull($fresh->ledger_posted_at);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertSame(1, LightningPayment::query()->reservingBalance()->count());
    }

    private function wallet(): array
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        return [$user, $wallet];
    }

    private function outgoing(User $user, Wallet $wallet, array $overrides = []): LightningPayment
    {
        static $counter = 0;
        $counter++;

        return LightningPayment::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'LN-RECON-'.str_pad((string) $counter, 4, '0', STR_PAD_LEFT),
            'network' => 'testnet4',
            'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => str_pad(dechex($counter), 64, '0', STR_PAD_LEFT),
            'payment_request' => 'lntb-test-outgoing-'.$counter,
            'amount_sats' => 10000,
            'amount_msat' => 10000000,
            'fee_limit_sats' => 100,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_UNKNOWN,
            'expires_at' => now()->addHour(),
            'metadata' => ['test' => true],
        ], $overrides));
    }

    private function lnd(): \Mockery\MockInterface
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'testnet4',
        ]);

        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'testnet4']],
            'synced_to_chain' => true,
        ]);

        return $lnd;
    }

    private function service(
        LndRestClient $lnd,
        ?ActivityLogger $activity = null,
        ?LedgerService $ledger = null,
    ): LightningWalletService {
        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        return new LightningWalletService(
            $lnd,
            $ledger ?? Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            $activity ?? Mockery::mock(ActivityLogger::class),
        );
    }
}
