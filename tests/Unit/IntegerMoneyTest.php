<?php

namespace Tests\Unit;

use App\Middleware\Pricing\IntegerMoney;
use PHPUnit\Framework\TestCase;

class IntegerMoneyTest extends TestCase
{
    public function test_btc_is_converted_to_integer_satoshis(): void
    {
        $this->assertSame(123456789, IntegerMoney::btcToSats('1.23456789'));
        $this->assertSame(100000000, IntegerMoney::btcToSats('1'));
    }

    public function test_btc_is_formatted_without_floating_point_math(): void
    {
        $this->assertSame('0.00001234', IntegerMoney::formatBtc(1234));
    }

    public function test_exchange_rates_are_scaled_and_rounded_to_nearest_integer(): void
    {
        $this->assertSame(11000000, IntegerMoney::decimalToScaled('110000.004', 2));
        $this->assertSame(11000001, IntegerMoney::decimalToScaled('110000.005', 2));
        $this->assertSame(600125, IntegerMoney::decimalToScaled('600.1246', 3));
    }
}
