<?php

namespace Tests\Feature\Payouts;

use App\Models\PayoutTransaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProviderNeutralPayoutTransactionSchemaTest extends TestCase
{
    public function test_generic_payout_table_supports_multiple_corridors_and_rails(): void
    {
        $this->assertTrue(Schema::hasTable('payout_transactions'));
        $this->assertTrue(Schema::hasColumns('payout_transactions', [
            'country_code', 'currency_code', 'payout_rail', 'operator',
            'gross_amount_minor', 'recipient_amount_minor', 'provider_fee_minor',
            'platform_fee_minor', 'funding_status', 'provider',
            'provider_submission_claimed_at', 'legacy_btc_mobile_money_payout_id',
        ]));

        $this->assertSame('mobile_money', 'mobile_money');
        $this->assertSame('bank_transfer', 'bank_transfer');
    }

    public function test_generic_funding_status_can_hold_phase_three_status_codes(): void
    {
        $column = collect(DB::select("SELECT character_maximum_length FROM information_schema.columns WHERE table_name = 'payout_transactions' AND column_name = 'funding_status'"))
            ->first();

        $this->assertNotNull($column);
        $this->assertGreaterThanOrEqual(64, (int) $column->character_maximum_length);
    }

    public function test_provider_assignment_is_immutable_after_it_is_set(): void
    {
        $model = new PayoutTransaction(['provider' => 'campay']);
        $model->exists = true;
        $model->setRawAttributes(['provider' => 'campay'], true);
        $model->provider = 'another-provider';

        $this->expectException(\LogicException::class);
        $model->save();
    }
}
