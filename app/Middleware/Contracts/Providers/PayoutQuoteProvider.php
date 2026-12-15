<?php

namespace App\Middleware\Contracts\Providers;

use App\Core\Payments\ValueObjects\PayoutQuote;
use App\Core\Payments\ValueObjects\PayoutQuoteRequest;

/** Optional provider-side quote capability. Central pricing remains valid when absent. */
interface PayoutQuoteProvider
{
    public function quote(PayoutQuoteRequest $request): PayoutQuote;
}
