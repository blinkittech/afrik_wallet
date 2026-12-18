<?php

namespace App\Middleware\Contracts\Providers;

use App\Middleware\Payments\ValueObjects\PayoutProviderError;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Normalized provider failure. Definitive means the provider confirms it did not accept the payout. */
final class PayoutProviderException extends RuntimeException
{
    public function __construct(
        public readonly PayoutProviderError $error,
        string $message,
        public readonly bool $definitiveNoAcceptance = false,
        ?Throwable $previous = null,
    ) {
        if ($definitiveNoAcceptance && ! in_array($error, [
            PayoutProviderError::VALIDATION,
            PayoutProviderError::INSUFFICIENT_PROVIDER_FUNDS,
            PayoutProviderError::REJECTED,
        ], true)) {
            throw new InvalidArgumentException('Only a confirmed provider rejection may be marked as definitive non-acceptance.');
        }
        parent::__construct($message, 0, $previous);
    }
}
