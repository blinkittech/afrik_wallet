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

        $page = app(BitcoinTransactionHistoryService::class)->paginate(
            $user,
            config('bitcoin.network', 'testnet4'),
            ['type' => 'local_payout'],
            20
        );

        $this->assertCount(1, $page->items());
        $this->assertSame('local_payout', $page->items()[0]->type);
        $this->assertSame('AFP-HISTORY-001', $page->items()[0]->reference);
        $this->assertSame(29500, (int) $page->items()[0]->payout_xaf);
        $this->assertSame('XAF', $page->items()[0]->currency);
    }
}
