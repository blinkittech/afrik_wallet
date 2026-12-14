<?php

namespace App\Middleware\Contracts\Providers;

/**
 * Optional capability contract for adapters that can identify payout rails.
 * An adapter without this contract is not eligible for corridor routing.
 */
interface PayoutRailCapabilities
{
    /** @return array<int, string> */
    public function rails(): array;
}
