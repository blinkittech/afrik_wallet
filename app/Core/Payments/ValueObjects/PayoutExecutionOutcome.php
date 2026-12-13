<?php

namespace App\Core\Payments\ValueObjects;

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
        if (strtoupper(trim($this->currency)) !== 'XAF') {
            throw new \InvalidArgumentException('Only normalized XAF payout outcomes are supported.');
        }
        if ($this->recipientAmount !== null && $this->recipientAmount < 0) {
            throw new \InvalidArgumentException('Recipient amount cannot be negative.');
        }
    }
}
