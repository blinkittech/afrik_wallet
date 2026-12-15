<?php

namespace App\Middleware\Compliance\Risk;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\PayoutRiskAssessment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Country- and currency-aware, explainable first-stage payout risk gate. */
class PayoutRiskAssessmentService
{
    public function assess(User $user, BtcMobileMoneyPayout|PayoutTransaction $payout): array
    {
        $assessmentQuery = PayoutRiskAssessment::query();
        $assessment = $payout instanceof PayoutTransaction
            ? $assessmentQuery->where('payout_transaction_id', $payout->getKey())->first()
            : $assessmentQuery->where('payout_id', $payout->getKey())->first();
        if ($assessment?->status === PayoutRiskAssessment::STATUS_CLEARED) {
            return ['status' => 'cleared', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }
        if ($assessment?->status === PayoutRiskAssessment::STATUS_BLOCKED) {
            throw ValidationException::withMessages(['risk' => 'This payout was blocked following compliance review.']);
        }
        if ($assessment?->status === PayoutRiskAssessment::STATUS_PENDING) {
            return ['status' => 'pending_review', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }

        $country = strtoupper(trim((string) $payout->country_code));
        $baseCountry = strtoupper((string) config('middleware.market.base_country', ''));
        $baseCurrency = strtoupper((string) config('middleware.market.base_currency', ''));
        $currencyMap = (array) config('middleware.market.currency_by_country', []);

        // Future payout products can expose generic currency_code/amount_minor
        // attributes. The existing mobile-money payout model is XAF-only.
        $currency = strtoupper(trim((string) ($payout->getAttribute('currency_code')
            ?: ($country === $baseCountry ? ($currencyMap[$country] ?? $baseCurrency) : ''))));
        $genericAmount = $payout->getAttribute('amount_minor');
        $amount = is_numeric($genericAmount)
            ? (int) $genericAmount
            : ($payout instanceof BtcMobileMoneyPayout && $country === $baseCountry && $currency === 'XAF' ? (int) $payout->payout_xaf : null);
        if ($payout instanceof PayoutTransaction) {
            $amount = (int) $payout->recipient_amount_minor;
        }

        if ($country === '' || $currency === '' || $amount === null) {
            throw ValidationException::withMessages([
                'risk' => 'Payout risk assessment cannot proceed because this market payout does not provide a supported country, currency and amount context.',
            ]);
        }

        $thresholds = (array) config('customer_kyc.risk.manual_review_thresholds', []);
        $threshold = data_get($thresholds, $country.'.'.$currency);
        $reasons = [];
        $score = 0;

        if (is_numeric($threshold) && (int) $threshold > 0 && $amount >= (int) $threshold) {
            $score += 50;
            $reasons[] = [
                'code' => 'high_value_payout',
                'message' => 'Payout amount meets or exceeds the configured country and currency manual-review threshold.',
                'observed_amount_minor' => $amount,
                'threshold_amount_minor' => (int) $threshold,
                'country_code' => $country,
                'currency_code' => $currency,
            ];
        }

        if ($reasons === []) {
            return ['status' => 'clear', 'risk_score' => $score, 'reasons' => []];
        }

        $assessment = PayoutRiskAssessment::query()->create([
            'payout_id' => $payout instanceof BtcMobileMoneyPayout ? $payout->getKey() : null,
            'payout_transaction_id' => $payout instanceof PayoutTransaction ? $payout->getKey() : null,
            'user_id' => $user->getKey(),
            'country_code' => $country,
            'currency_code' => $currency,
            'amount_minor' => $amount,
            'risk_score' => min(100, $score),
            'decision' => 'manual_review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => $reasons,
        ]);

        return ['status' => 'pending_review', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
    }
}
