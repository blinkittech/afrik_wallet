<?php

namespace Tests\Unit\Payouts;

use App\Middleware\Payments\Payouts\PayoutExecutionOutcomeFactory;
use App\Models\PayoutTransaction;
use PHPUnit\Framework\TestCase;

class PayoutExecutionOutcomeFactoryTest extends TestCase
{
    public function test_canonical_outcome_uses_the_authorized_currency_not_a_country_default_map(): void
    {
        $payout = new PayoutTransaction([
            'reference' => 'AFRIK-NGN-TEST-1',
            'country_code' => 'NG',
            'currency_code' => 'NGN',
            'operator' => 'BANK',
            'recipient_reference' => '0123456789',
            'recipient_details' => ['account' => '0123456789'],
            'provider' => 'example-provider',
        ]);

        $outcome = (new PayoutExecutionOutcomeFactory())->fromProviderResult($payout, [
            'provider' => 'example-provider',
            'external_reference' => 'AFRIK-NGN-TEST-1',
            'status' => 'SUCCESSFUL',
            'currency' => 'NGN',
            'operator' => 'BANK',
            'to' => '0123456789',
            'amount' => '25000',
        ]);

        self::assertSame('NGN', $outcome->currency);
        self::assertSame(25000, $outcome->recipientAmount);
    }
}
