<?php

namespace Tests\Feature\Lightning;

use App\Models\LightningPayment;
use App\Models\TransactionLimitReservation;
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
        $expiredLimit = $this->limitReservation($user, $expired);

        $lnd = $this->lnd();
        $lnd->shouldReceive('trackPayment')->once()->with($inFlight->payment_hash)->andReturn([
            'status' => 'IN_FLIGHT',
            'payment_hash' => $inFlight->payment_hash,
        ]);
        $lnd->shouldNotReceive('sendPayment');

        $service = $this->service($lnd);
        $this->assertSame(2, $service->reconcile(50));

        $this->assertSame(LightningPayment::STATUS_EXPIRED, $expired->fresh()->status);
        $this->assertSame(TransactionLimitReservation::RELEASED, $expiredLimit->fresh()->status);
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

    public function test_success_response_with_malformed_fee_value_stays_unknown_and_reserved(): void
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
            'fee_sat' => 'not-an-integer',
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

    public function test_terminal_payment_limit_reservations_are_repaired_after_interrupted_finalization(): void
    {
        [$user, $wallet] = $this->wallet();
        $failed = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_FAILED,
            'reservation_released_at' => now(),
        ]);
        $succeeded = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_SUCCEEDED,
            'fee_sats' => 7,
            'total_debit_sats' => 10007,
            'settled_at' => now(),
            'ledger_posted_at' => now(),
        ]);
        $failedLimit = $this->limitReservation($user, $failed);
        $successLimit = $this->limitReservation($user, $succeeded);

        $lnd = $this->lnd();
        $lnd->shouldNotReceive('trackPayment');
        $lnd->shouldNotReceive('sendPayment');

        $this->assertSame(2, $this->service($lnd)->reconcile(50));
        $this->assertSame(TransactionLimitReservation::RELEASED, $failedLimit->fresh()->status);
        $this->assertSame(TransactionLimitReservation::CONSUMED, $successLimit->fresh()->status);
    }

    public function test_outgoing_payment_can_be_cancelled_before_authorization_and_releases_allowance(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_PENDING_2FA,
            'challenge_expires_at' => now()->addMinutes(5),
            'reserved_at' => null,
            'authorized_at' => null,
        ]);
        $limit = $this->limitReservation($user, $payment);

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once()->withArgs(function ($event, $owner, $description, $context, $request): bool {
            return $event === 'lightning.wallet.payment_cancelled' && $owner instanceof User;
        });
        $lnd = Mockery::mock(LndRestClient::class);
        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            Mockery::mock(BitcoinRpcClient::class),
            Mockery::mock(TwoFactorService::class),
            $activity,
        );

        $updated = $service->cancelOutgoingPayment($user, $payment->id, \Illuminate\Http\Request::create('/api/lightning/payments/'.$payment->id.'/cancel', 'POST'));

        $this->assertSame(LightningPayment::STATUS_CANCELLED, $updated->status);
        $this->assertNull($updated->reserved_at);
        $this->assertSame(TransactionLimitReservation::RELEASED, $limit->fresh()->status);
    }

    public function test_outgoing_payment_cannot_be_cancelled_after_authorization_started(): void
    {
        [$user, $wallet] = $this->wallet();
        $payment = $this->outgoing($user, $wallet, [
            'status' => LightningPayment::STATUS_IN_FLIGHT,
            'authorized_at' => now(),
            'reserved_at' => now(),
            'total_debit_sats' => 10100,
        ]);
        $limit = $this->limitReservation($user, $payment);
        $service = new LightningWalletService(
            Mockery::mock(LndRestClient::class),
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            Mockery::mock(BitcoinRpcClient::class),
            Mockery::mock(TwoFactorService::class),
            Mockery::mock(ActivityLogger::class),
        );

        try {
            $service->cancelOutgoingPayment($user, $payment->id, \Illuminate\Http\Request::create('/api/lightning/payments/'.$payment->id.'/cancel', 'POST'));
            $this->fail('An in-flight Lightning payment must not be cancelled locally.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(LightningPayment::STATUS_IN_FLIGHT, $payment->fresh()->status);
            $this->assertSame(TransactionLimitReservation::RESERVED, $limit->fresh()->status);
        }
    }

    private function limitReservation(User $user, LightningPayment $payment): TransactionLimitReservation
    {
        return TransactionLimitReservation::query()->create([
            'user_id' => $user->getKey(),
            'transaction_type' => 'lightning_send',
            'transaction_reference' => $payment->reference,
            'country_code' => null,
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'amount' => (int) $payment->amount_sats + (int) $payment->fee_limit_sats,
            'status' => TransactionLimitReservation::RESERVED,
            'reserved_at' => now(),
        ]);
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
