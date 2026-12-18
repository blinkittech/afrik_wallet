<?php

namespace App\Middleware\Payments\Payouts;

use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Middleware\Payments\ValueObjects\PayoutExecutionStatus;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use RuntimeException;

/** Translates provider-normalized data into the deliberately smaller Core contract. */
final class PayoutExecutionOutcomeFactory
{
    public function fromProviderResult(BtcMobileMoneyPayout|PayoutTransaction $payout, array $result): PayoutExecutionOutcome
    {
        $status = strtoupper(trim((string) ($result['status'] ?? '')));
        $mapped = match ($status) {
            'PENDING' => PayoutExecutionStatus::PENDING,
            'PROCESSING' => PayoutExecutionStatus::PROCESSING,
            'SUCCESSFUL' => PayoutExecutionStatus::SUCCESSFUL,
            'FAILED' => PayoutExecutionStatus::FAILED,
            default => throw new RuntimeException('Provider returned an unsupported payout status.'),
        };

        $expectedCurrency = $payout instanceof PayoutTransaction
            ? strtoupper(trim((string) $payout->currency_code))
            : $this->currencyForCountry((string) $payout->country_code);
        if (! preg_match('/^[A-Z]{3}$/', $expectedCurrency)) {
            throw new RuntimeException('Canonical payout currency is invalid.');
        }
        if (strtoupper(trim((string) ($result['currency'] ?? ''))) !== $expectedCurrency) {
            throw new RuntimeException('Provider outcome currency does not match the authorized payout market.');
        }
        if (! isset($result['external_reference'])
            || ! hash_equals((string) $payout->reference, (string) $result['external_reference'])) {
            throw new RuntimeException('Provider outcome does not match the AFRIK payout reference.');
        }
        if (isset($result['provider']) && $payout->provider !== null
            && ! hash_equals(strtolower((string) $payout->provider), strtolower((string) $result['provider']))) {
            throw new RuntimeException('Provider outcome identity does not match the assigned adapter.');
        }
        if (isset($result['reference']) && $payout->provider_reference !== null
            && ! hash_equals((string) $payout->provider_reference, (string) $result['reference'])) {
            throw new RuntimeException('Provider outcome reference does not match the initiated execution.');
        }
        $recipient = $payout instanceof PayoutTransaction
            ? (string) ($payout->recipient_reference ?? ((array) $payout->recipient_details)['phone'] ?? '')
            : (string) $payout->recipient_phone;
        if (isset($result['to']) && ! hash_equals($recipient, (string) $result['to'])) {
            throw new RuntimeException('Provider outcome recipient does not match the authorized recipient.');
        }
        if (isset($result['operator'])
            && strtoupper((string) $result['operator']) !== strtoupper((string) $payout->operator)) {
            throw new RuntimeException('Provider outcome operator does not match the authorized network.');
        }

        $amount = $this->wholeAmount($result['amount'] ?? null);

        return new PayoutExecutionOutcome(
            payoutReference: (string) $payout->reference,
            status: $mapped,
            currency: $expectedCurrency,
            recipientAmount: $amount,
            recipientPhone: isset($result['to']) ? (string) $result['to'] : null,
            operator: isset($result['operator']) ? strtoupper((string) $result['operator']) : null,
        );
    }

    private function currencyForCountry(string $country): string
    {
        $map = (array) config('middleware.market.currency_by_country', []);
        $currency = strtoupper(trim((string) ($map[strtoupper(trim($country))] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new RuntimeException('No payout currency is configured for the authorized country.');
        }
        return $currency;
    }

    private function wholeAmount(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = trim((string) $value);
        return preg_match('/^\d+(?:\.0+)?$/', $value) ? (int) $value : null;
    }
}
