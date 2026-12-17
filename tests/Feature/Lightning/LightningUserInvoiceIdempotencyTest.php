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
use App\Services\Lightning\LndInvoiceNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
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
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->with(10000, 'Test deposit', 3600, Mockery::type('string'))->andThrow(new RuntimeException('LND request timed out.'));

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

        $key = (string) Str::uuid();
        $first = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);
        $second = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $first->status);
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $second->status);
        $this->assertSame($key, $second->idempotency_key);
        $this->assertStringStartsWith('pending://', $second->payment_request);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $second->payment_hash);
        $this->assertNotEmpty(data_get($second->metadata, 'invoice_creation.preimage_encrypted'));
        $this->assertSame(hash('sha256', hex2bin(\Illuminate\Support\Facades\Crypt::decryptString(data_get($second->metadata, 'invoice_creation.preimage_encrypted')))), $second->payment_hash);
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
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new RuntimeException('LND request timed out.'));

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

        $key = (string) Str::uuid();
        $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);

        try {
            $service->createReceiveInvoice($user, 20000, 'Different deposit', ['source' => 'user_api'], $key);
            $this->fail('A different request payload must not reuse the idempotency key.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }

        $this->assertSame(1, LightningPayment::query()->count());
    }

    public function test_uncertain_invoice_creation_is_recovered_by_lookup_without_creating_another_invoice(): void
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
            'chains' => [['network' => 'testnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new RuntimeException('response lost after LND accepted request'));
        $lnd->shouldReceive('lookupInvoice')->twice()->andReturnUsing(function (string $hash): array {
            return [
                'state' => 'OPEN',
                'r_hash' => base64_encode(hex2bin($hash)),
                'payment_request' => 'lntb-recovered-invoice',
                'value_msat' => '10000000',
                'creation_date' => (string) now()->timestamp,
                'expiry' => '3600',
            ];
        });

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4', 'initialblockdownload' => false,
        ]);

        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->twice();

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            $activity,
        );

        $key = (string) Str::uuid();
        $unknown = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $unknown->status);

        $this->assertSame(1, $service->reconcile(50));
        $recovered = $unknown->fresh();
        $this->assertSame(LightningPayment::STATUS_PENDING, $recovered->status);
        $this->assertSame('lntb-recovered-invoice', $recovered->payment_request);
        $this->assertNull(data_get($recovered->metadata, 'invoice_creation.preimage_encrypted'));
    }

    public function test_missing_lnd_invoice_is_recreated_with_the_same_persisted_preimage(): void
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
            'chains' => [['network' => 'testnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new RuntimeException('initial request failed'));
        $lnd->shouldReceive('lookupInvoice')->once()->andThrow(new LndInvoiceNotFoundException());
        $lnd->shouldReceive('lookupInvoice')->once()->andReturnUsing(function (string $hash): array {
            return ['state' => 'OPEN', 'r_hash' => base64_encode(hex2bin($hash)), 'payment_request' => 'lntb-recreated-invoice', 'value_msat' => '10000000'];
        });

        $expectedPreimage = null;
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->withArgs(function ($amount, $memo, $expiry, $preimage) use (&$expectedPreimage): bool {
            $expectedPreimage = $preimage;
            return $amount === 10000 && $memo === 'Test deposit' && $expiry === 3600 && is_string($preimage) && strlen($preimage) === 32;
        })->andReturnUsing(function ($amount, $memo, $expiry, $preimage): array {
            return [
                'r_hash' => base64_encode(hash('sha256', $preimage, true)),
                'payment_request' => 'lntb-recreated-invoice',
            ];
        });

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4', 'initialblockdownload' => false,
        ]);
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->twice();

        $service = new LightningWalletService(
            $lnd,
            Mockery::mock(LedgerService::class),
            Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin,
            Mockery::mock(TwoFactorService::class),
            $activity,
        );

        $key = (string) Str::uuid();
        $unknown = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], $key);
        $persistedHex = \Illuminate\Support\Facades\Crypt::decryptString(data_get($unknown->metadata, 'invoice_creation.preimage_encrypted'));
        $persistedPreimage = hex2bin($persistedHex);

        $this->assertSame(1, $service->reconcile(50));
        $this->assertSame($persistedPreimage, $expectedPreimage);
        $this->assertSame(LightningPayment::STATUS_PENDING, $unknown->fresh()->status);
        $this->assertSame('lntb-recreated-invoice', $unknown->fresh()->payment_request);
    }

    public function test_interrupted_creating_claim_is_recovered_after_restart_with_its_original_preimage(): void
    {
        config([
            'bitcoin.enabled' => true,
            'bitcoin.network' => 'testnet4',
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.network' => 'testnet',
            'bitcoin.lightning.max_invoice_sats' => 100000000,
        ]);

        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet',
            'status' => 'active',
        ]);
        $preimage = random_bytes(32);
        $paymentHash = hash('sha256', $preimage);
        $payment = LightningPayment::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference' => 'LN-INTERRUPTED-CREATE-'.strtoupper(bin2hex(random_bytes(4))),
            'idempotency_key' => (string) Str::uuid(),
            'network' => 'testnet',
            'direction' => LightningPayment::DIRECTION_INCOMING,
            'payment_hash' => $paymentHash,
            'payment_request' => 'pending://afrik-lightning-invoice/interrupted',
            'amount_sats' => 10000,
            'amount_msat' => 10000000,
            'fee_limit_sats' => 0,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_CREATING,
            'expires_at' => now()->subMinutes(6),
            'metadata' => [
                'source' => 'user_api',
                'memo' => 'Restart recovery deposit',
                'invoice_creation' => [
                    'preimage_encrypted' => Crypt::encryptString(bin2hex($preimage)),
                    'expiry_seconds' => 3600,
                ],
            ],
        ]);

        // created_at and updated_at are intentionally not mass assignable on
        // LightningPayment. Persist the stale timestamps explicitly so this
        // fixture genuinely represents a process interrupted more than five
        // minutes ago and enters the reconciliation recovery path.
        $interruptedAt = now()->subMinutes(6);
        $payment->forceFill([
            'created_at' => $interruptedAt,
            'updated_at' => $interruptedAt,
        ])->saveQuietly();
        $this->assertTrue($payment->fresh()->created_at->lte(now()->subMinutes(5)));

        $lnd = Mockery::mock(LndRestClient::class);
        $lnd->shouldReceive('getInfo')->once()->andReturn([
            'chains' => [['network' => 'testnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('lookupInvoice')->once()->with($paymentHash)
            ->andThrow(new LndInvoiceNotFoundException());
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->withArgs(
            function ($amount, $memo, $expiry, $persistedPreimage) use ($preimage): bool {
                return $amount === 10000
                    && $memo === 'Restart recovery deposit'
                    && $expiry === 3600
                    && hash_equals($preimage, $persistedPreimage);
            }
        )->andReturn([
            'r_hash' => base64_encode(hex2bin($paymentHash)),
            'payment_request' => 'lntb-restarted-invoice',
        ]);
        // The same reconciliation pass refreshes the newly recovered pending invoice.
        $lnd->shouldReceive('lookupInvoice')->once()->with($paymentHash)->andReturn([
            'state' => 'OPEN',
            'r_hash' => base64_encode(hex2bin($paymentHash)),
            'payment_request' => 'lntb-restarted-invoice',
            'value_msat' => '10000000',
        ]);

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->once()->andReturn([
            'chain' => 'testnet4', 'initialblockdownload' => false,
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

        $this->assertGreaterThanOrEqual(1, $service->reconcile(50));
        $this->assertSame(LightningPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame('lntb-restarted-invoice', $payment->fresh()->payment_request);
        $this->assertNull(data_get($payment->fresh()->metadata, 'invoice_creation.preimage_encrypted'));
    }

    public function test_recovered_settled_invoice_is_credited_once_after_exact_amount_verification(): void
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
            'chains' => [['network' => 'testnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new RuntimeException('response lost'));
        $lnd->shouldReceive('lookupInvoice')->once()->andReturnUsing(function (string $hash): array {
            return [
                'state' => 'SETTLED',
                'r_hash' => base64_encode(hex2bin($hash)),
                'payment_request' => 'lntb-settled-recovered-invoice',
                'value_msat' => '10000000',
                'amt_paid_msat' => '10000000',
                'creation_date' => (string) now()->timestamp,
                'settle_date' => (string) now()->timestamp,
                'expiry' => '3600',
            ];
        });

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4', 'initialblockdownload' => false,
        ]);
        $ledger = Mockery::mock(LedgerService::class);
        $ledger->shouldReceive('creditLightningWalletReceive')->once()->andReturnUsing(function (LightningPayment $payment): bool {
            $payment->forceFill(['ledger_posted_at' => now()])->save();
            return true;
        });
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->times(3);

        $service = new LightningWalletService(
            $lnd, $ledger, Mockery::mock(BitcoinUserBalanceService::class), $bitcoin,
            Mockery::mock(TwoFactorService::class), $activity,
        );

        $payment = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], (string) Str::uuid());
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $payment->status);
        $this->assertSame(1, $service->reconcile(50));

        $settled = $payment->fresh();
        $this->assertSame(LightningPayment::STATUS_SUCCEEDED, $settled->status);
        $this->assertNotNull($settled->ledger_posted_at);
        $this->assertSame('lntb-settled-recovered-invoice', $settled->payment_request);
    }

    public function test_reconciliation_does_not_accept_a_recovered_invoice_with_a_different_amount(): void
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
            'chains' => [['network' => 'testnet']], 'synced_to_chain' => true,
        ]);
        $lnd->shouldReceive('createInvoiceWithPreimage')->once()->andThrow(new RuntimeException('response lost'));
        $lnd->shouldReceive('lookupInvoice')->once()->andReturnUsing(function (string $hash): array {
            return [
                'state' => 'OPEN',
                'r_hash' => base64_encode(hex2bin($hash)),
                'payment_request' => 'lntb-wrong-amount-invoice',
                'value_msat' => '9999000',
            ];
        });

        $bitcoin = Mockery::mock(BitcoinRpcClient::class);
        $bitcoin->shouldReceive('getBlockchainInfo')->twice()->andReturn([
            'chain' => 'testnet4', 'initialblockdownload' => false,
        ]);
        $activity = Mockery::mock(ActivityLogger::class);
        $activity->shouldReceive('log')->once();

        $service = new LightningWalletService(
            $lnd, Mockery::mock(LedgerService::class), Mockery::mock(BitcoinUserBalanceService::class),
            $bitcoin, Mockery::mock(TwoFactorService::class), $activity,
        );

        $payment = $service->createReceiveInvoice($user, 10000, 'Test deposit', ['source' => 'user_api'], (string) Str::uuid());
        $this->assertSame(0, $service->reconcile(50));
        $this->assertSame(LightningPayment::STATUS_UNKNOWN, $payment->fresh()->status);
        $this->assertStringStartsWith('pending://', $payment->fresh()->payment_request);
        $this->assertNotEmpty(data_get($payment->fresh()->metadata, 'invoice_creation.preimage_encrypted'));
    }
}
