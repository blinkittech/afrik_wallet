<?php

namespace Tests\Unit\Middleware;

use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Middleware\Payments\ValueObjects\PayoutExecutionStatus;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PayoutExecutionOutcomeCurrencyTest extends TestCase
{
    public function test_core_outcome_accepts_valid_iso_currency_without_provider_or_market_coupling(): void
    {
        foreach (['XAF', 'NGN', 'KES', 'GHS'] as $currency) {
            $outcome = new PayoutExecutionOutcome('payout-ref', PayoutExecutionStatus::SUCCESSFUL, $currency, 100, null, null);
            self::assertSame($currency, $outcome->currency);
        }
    }

    public function test_core_outcome_rejects_invalid_currency_code(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PayoutExecutionOutcome('payout-ref', PayoutExecutionStatus::SUCCESSFUL, 'XAF1', 100, null, null);
    }
}
