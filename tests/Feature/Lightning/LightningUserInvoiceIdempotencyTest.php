<?php

namespace Tests\Feature\Lightning;

use App\Models\LightningPayment;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Services\Ledger\LedgerService;
use App\Services\Lightning\LightningWalletService;
use App\Services\Lightning\LndRestClient;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class LightningUserInvoiceIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_uncertain_invoice_creation_is_not_retried_with_the_same_idempotency_key(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'testnet',
            'bitcoin.lightning.max_invoice_sats' => 100000000,
        ]);

        $user = User::factory()->create();
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->twice()->andReturn([
            'chains' => [['network' => 'testnet']],
            'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoice')->once()->with(10000, 'Test deposit', 3600)->andThrow(new RuntimeException('LND request timed out.'));

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once()->with(
            'lightning.wallet.invoice_creation_unknown',
            Mockery::type(User::class),
            Mockery::type('string'),
            Mockery::type('array')
        );

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            $activity,
        );

        $key = (string) \Illuminate\Support\Str::uuid();
        $first = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);
        $second = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $first->status);
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $second->status);
        $this->assertSame($key, $second->idempotency_key);
        $this->assertStringStartsWith('pending://', $second->payment_request);
        $this->assertSame(1, LightningPayment::query()->count());
    }

    public function test_lightning_invoice_idempotency_key_rejects_a_different_payload(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'testnet',
            'bitcoin.lightning.max_invoice_sats' => 100000000,
        ]);

        $user = User::factory()->create();
        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->twice()->andReturn([
            'chains' => [['network' => 'testnet']],
            'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoice')->once()->andThrow(new RuntimeException('LND request timed out.'));

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4',
            'initialblockdownload' => false,
        ]);

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once();

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            $activity,
        );

        $key = (string) \Illuminate\Support\Str::uuid();
        $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);

        try {
            $service->createReceiveInvoice($user, 20000, 'Different deposit', ['source' => 'user_api'], $key);
            $this->fail('A different request payload must not reuse the idempotency key.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertSame(1, LightningPayment::query()->count());
    }
}
