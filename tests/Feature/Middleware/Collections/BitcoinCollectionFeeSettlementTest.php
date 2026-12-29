<?php

namespace Tests\Feature\Middleware\Collections;

use App\Middleware\Payments\Collections\BitcoinCollectionFeeSettlementService;
use App\Models\BitcoinCollectionSession;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BitcoinCollectionFeeSettlementTest extends TestCase
{
    use RefreshDatabase;

    private function collectionWithFee(): BitcoinCollectionSession
    {
        $owner = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $owner->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);
        $address = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'bc1q' . strtolower(Str::random(38)),
            'network' => 'main',
            'address_type' => 'bech32',
            'label' => 'Collection fee test',
            'script_pub_key' => '0014' . str_repeat('a', 40),
            'status' => 'active',
            'is_used' => false,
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

        return BitcoinCollectionSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'owner_user_id' => $owner->getKey(),
            'wallet_id' => $wallet->id,
            'wallet_address_id' => $address->id,
            'network' => 'main',
            'source' => 'personal',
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
            'idempotency_key' => 'fee-test-' . Str::random(12),
            'request_hash' => hash('sha256', Str::uuid()->toString()),
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function test_partial_credit_does_not_settle_collection_fee(): void
    {
        $session = $this->collectionWithFee();

        $settled = app(BitcoinCollectionFeeSettlementService::class)
            ->settleIfComplete($session, 10099);

        $this->assertFalse($settled);
        $this->assertNull($session->fresh()->fee_settled_at);
        $this->assertDatabaseCount('ledger_transactions', 0);
    }

    public function test_full_credit_posts_one_balanced_fee_journal_and_is_idempotent(): void
    {
        $session = $this->collectionWithFee();
        $service = app(BitcoinCollectionFeeSettlementService::class);

        $this->assertTrue($service->settleIfComplete($session, 10100));
        $this->assertFalse($service->settleIfComplete($session->fresh(), 10100));

        $this->assertNotNull($session->fresh()->fee_settled_at);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $journal = LedgerTransaction::query()->where('reference', 'bitcoin-collection-fee:' . $session->uuid)->firstOrFail();
        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->get();

        $this->assertCount(2, $entries);
        $this->assertSame(100, (int) $entries->where('direction', 'debit')->sum('amount_sats'));
        $this->assertSame(100, (int) $entries->where('direction', 'credit')->sum('amount_sats'));
    }
}
