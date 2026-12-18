<?php

namespace App\Middleware\Pricing;

use Illuminate\Validation\ValidationException;

final class IntegerMoney
{
    public static function decimalToScaled(string $value, int $scale): int
    {
        $value = trim($value);
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m)) {
            throw new \InvalidArgumentException('Invalid decimal rate.');
        }

        $whole = (int) $m[1];
        $rawFraction = $m[2] ?? '';
        $fraction = (int) substr(str_pad($rawFraction, $scale, '0'), 0, $scale);
        $factor = 10 ** $scale;

        if (strlen($rawFraction) > $scale && (int) $rawFraction[$scale] >= 5) {
            $fraction++;
            if ($fraction >= $factor) {
                $whole++;
                $fraction = 0;
            }
        }

        if ($whole > intdiv(PHP_INT_MAX - $fraction, $factor)) {
            throw new \OverflowException('Rate exceeds supported integer range.');
        }

        return ($whole * $factor) + $fraction;
    }

    public static function btcToSats(string $btc): int
    {
        if (! preg_match('/^(\d{1,8})(?:\.(\d{1,8}))?$/', trim($btc), $m)) {
            throw ValidationException::withMessages(['amount_btc' => 'Enter a BTC amount with up to 8 decimal places.']);
        }

        $whole = (int) $m[1];
        $fraction = (int) str_pad($m[2] ?? '', 8, '0');
        return ($whole * 100_000_000) + $fraction;
    }

    public static function formatBtc(int $sats): string
    {
        return intdiv($sats, 100_000_000) . '.' . str_pad((string) ($sats % 100_000_000), 8, '0', STR_PAD_LEFT);
    }
}
