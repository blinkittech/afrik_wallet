<?php

namespace App\Middleware\Pricing;

use RuntimeException;

/**
 * Reads the centrally administered USD/XAF rate.
 *
 * Rates are stored as milli-XAF per USD to avoid floating-point persistence.
 * A missing rate deliberately disables payout quoting rather than silently
 * substituting a public market feed for the operator-approved business rate.
 */
class UsdXafRateService
{
    public function getRate(): array
    {
        $milli = config('services.usd_xaf.rate_milli');

        if ((! is_int($milli) && ! (is_string($milli) && ctype_digit($milli)))
            || (int) $milli < 1
            || (int) $milli > 1000000000) {
            throw new RuntimeException('The administrator has not configured a valid USD/XAF exchange rate.');
        }

        $milli = (int) $milli;

        return [
            'rate' => number_format($milli / 1000, 3, '.', ''),
            'rate_milli' => $milli,
            'source' => 'admin_configured',
            'retrieved_at' => now()->toIso8601String(),
            'is_stale' => false,
        ];
    }
}
