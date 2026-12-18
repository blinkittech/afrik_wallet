<?php

namespace App\Middleware\Payments\ValueObjects;

/**
 * Provider-neutral evidence used by Core to decide a payout's financial state.
 * Provider names, provider references and raw provider payloads are deliberately excluded.
 */
final readonly class PayoutExecutionOutcome
{
    public function __construct(
        public string $payoutReference,
        public PayoutExecutionStatus $status,
        public string $currency,
        public ?int $recipientAmount,
        public ?string $recipientPhone,
        public ?string $operator,
    ) {
        if (trim($this->payoutReference) === '') {
            throw new \InvalidArgumentException('A payout reference is required.');
        }
        if (! preg_match('/^[A-Z]{3}$/', strtoupper(trim($this->currency)))) {
            throw new \InvalidArgumentException('A valid three-letter payout currency is required.');
        }
        if ($this->recipientAmount !== null && $this->recipientAmount < 0) {
            throw new \InvalidArgumentException('Recipient amount cannot be negative.');
        }
    }
}
