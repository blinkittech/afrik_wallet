<?php

namespace App\Middleware\Contracts\Providers;

use App\Services\Providers\FiatPayoutProvider;

/**
 * Middleware-facing payout provider contract.
 * Extending the existing contract keeps current payout workflows compatible
 * while new middleware services depend on this domain-level interface.
 */
interface PayoutProvider extends FiatPayoutProvider
{
}
