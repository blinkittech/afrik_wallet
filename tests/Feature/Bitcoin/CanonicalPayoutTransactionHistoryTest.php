<?php

namespace Tests\Feature\Bitcoin;

use App\Models\User;
use App\Services\Bitcoin\BitcoinTransactionHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CanonicalPayoutTransactionHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_provider_neutral_payouts_appear_in_customer_unified_history_once(): void
    {
        $user = User::factory()->create();
        $now = now();

        DB::table('payout_transactions')->insert([
            'user_id' => $user->getKey(),
            'reference' => 'AFP-HISTORY-001',
            'idempotency_key' => (string) Str::uuid(),
            'network' => config('bitcoin.network', 'testnet4'),
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
            'recipient_reference' => '237670000123',
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'amount_sats' => 250000,
            'gross_amount_minor' => 30000,
            'recipient_amount_minor' => 29500,
            'provider_fee_minor' => 500,
            'platform_fee_minor' => 0,
            'status' => 'settled',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('payout_transactions')->insert([
            'user_id' => $user->getKey(),
            'reference' => 'AFP-HISTORY-USD-002',
            'idempotency_key' => (string) Str::uuid(),
            'network' => config('bitcoin.network', 'testnet4'),
            'country_code' => 'US',
            'currency_code' => 'USD',
            'payout_rail' => 'bank_transfer',
            'operator' => null,
            'recipient_reference' => 'acct-test-002',
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'amount_sats' => 500000,
            'gross_amount_minor' => 12500,
            'recipient_amount_minor' => 12300,
            'provider_fee_minor' => 150,
            'platform_fee_minor' => 50,
            'status' => 'settled',
            'created_at' => $now->copy()->addSecond(),
            'updated_at' => $now->copy()->addSecond(),
        ]);

        $page = app(BitcoinTransactionHistoryService::class)->paginate(
            $user,
            config('bitcoin.network', 'testnet4'),
            ['type' => 'local_payout'],
            20
        );

        $this->assertCount(2, $page->items());
        $usd = collect($page->items())->firstWhere('reference', 'AFP-HISTORY-USD-002');
        $xaf = collect($page->items())->firstWhere('reference', 'AFP-HISTORY-001');

        $this->assertSame('local_payout', $xaf->type);
        $this->assertSame(29500, (int) $xaf->local_amount_minor);
        $this->assertSame(500, (int) $xaf->local_fee_minor);
        $this->assertSame('XAF', $xaf->currency_code);
        $this->assertSame(12300, (int) $usd->local_amount_minor);
        $this->assertSame(200, (int) $usd->local_fee_minor);
        $this->assertSame('USD', $usd->currency_code);
        $this->assertFalse(property_exists($usd, 'payout_xaf'));
        $this->assertFalse(property_exists($usd, 'fee_xaf'));
    }
}
