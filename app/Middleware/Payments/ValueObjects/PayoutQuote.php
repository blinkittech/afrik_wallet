<?php

namespace App\Middleware\Payments\ValueObjects;

/** Normalized quote evidence. Amounts are integer minor units, never floats. */
final readonly class PayoutQuote
{
    public function __construct(
        public string $currencyCode,
        public int $grossAmountMinor,
        public int $recipientAmountMinor,
        public int $providerFeeMinor,
        public int $platformFeeMinor,
        public ?string $providerQuoteReference = null,
        public ?\DateTimeImmutable $expiresAt = null,
        public array $metadata = [],
    ) {
        if (! preg_match('/^[A-Z]{3}$/', strtoupper(trim($currencyCode)))
            || min($grossAmountMinor, $recipientAmountMinor, $providerFeeMinor, $platformFeeMinor) < 0
            || $grossAmountMinor <= 0 || $recipientAmountMinor <= 0) {
            throw new \InvalidArgumentException('Normalized payout quote amounts are invalid.');
        }
    }
}
