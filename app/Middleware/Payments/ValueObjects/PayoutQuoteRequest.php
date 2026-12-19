<?php

namespace App\Middleware\Payments\ValueObjects;

/** Immutable, provider-neutral description of a requested fiat payout quote. */
final readonly class PayoutQuoteRequest
{
    public function __construct(
        public string $countryCode,
        public string $currencyCode,
        public string $payoutRail,
        public string $operator,
        public string $recipientReference,
        public int $amount,
        public string $amountCurrency,
        public string $network,
        public string $reference,
        public array $recipientDetails = [],
    ) {
        if (! preg_match('/^[A-Z]{2}$/', strtoupper(trim($countryCode)))
            || ! preg_match('/^[A-Z]{3}$/', strtoupper(trim($currencyCode)))
            || trim($payoutRail) === '' || trim($operator) === ''
            || trim($recipientReference) === '' || $amount <= 0
            || ! preg_match('/^[A-Z]{3}$/', strtoupper(trim($amountCurrency)))
            || trim($network) === '' || trim($reference) === '') {
            throw new \InvalidArgumentException('Payout quote request contains invalid corridor or amount data.');
        }
    }
}
