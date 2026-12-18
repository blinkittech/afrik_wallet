<?php

namespace App\Middleware\Payments\ValueObjects;

enum PayoutProviderError: string
{
    case VALIDATION = 'validation';
    case INSUFFICIENT_PROVIDER_FUNDS = 'insufficient_provider_funds';
    case UNAVAILABLE = 'unavailable';
    case TIMEOUT = 'timeout';
    case AUTHENTICATION = 'authentication';
    case RATE_LIMITED = 'rate_limited';
    case REJECTED = 'rejected';
    case UNKNOWN = 'unknown';
}
