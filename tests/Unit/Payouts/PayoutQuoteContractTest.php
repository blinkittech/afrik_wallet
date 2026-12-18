<?php

namespace Tests\Unit\Payouts;

use App\Middleware\Payments\ValueObjects\PayoutProviderError;
use App\Middleware\Payments\ValueObjects\PayoutQuote;
use App\Middleware\Payments\ValueObjects\PayoutQuoteRequest;
use PHPUnit\Framework\TestCase;

class PayoutQuoteContractTest extends TestCase
{
    public function test_quote_request_is_provider_neutral_and_validates_corridor(): void
    {
        $request = new PayoutQuoteRequest('CM', 'XAF', 'mobile_money', 'MTN', '237670000000', 2500, 'XAF', 'mainnet', 'AFRIK-PAYOUT-1');
        self::assertSame('CM', $request->countryCode);
        self::assertSame('mobile_money', $request->payoutRail);
        self::assertSame(2500, $request->amount);
    }

    public function test_quote_request_rejects_invalid_corridor_or_non_positive_amount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PayoutQuoteRequest('CAME', 'XAF', 'mobile_money', 'MTN', '237670000000', 0, 'XAF', 'mainnet', 'AFRIK-PAYOUT-2');
    }

    public function test_normalized_quote_uses_integer_minor_units(): void
    {
        $quote = new PayoutQuote('XAF', 1200, 1000, 100, 100, 'QUOTE-1');
        self::assertSame(1200, $quote->grossAmountMinor);
        self::assertSame(1000, $quote->recipientAmountMinor);
    }

    public function test_normalized_quote_rejects_negative_fees(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PayoutQuote('XAF', 1200, 1000, -1, 0);
    }

    public function test_provider_error_taxonomy_is_stable(): void
    {
        self::assertSame('timeout', PayoutProviderError::TIMEOUT->value);
        self::assertSame('unknown', PayoutProviderError::UNKNOWN->value);
    }
}
