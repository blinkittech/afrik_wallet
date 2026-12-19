<?php

namespace App\Middleware\Compliance\Risk;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\PayoutRiskAssessment;
use App\Models\PayoutMarket;
use App\Models\PayoutMarketRiskPolicy;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Schema;

/** Country- and denomination-aware, explainable outgoing transaction risk gate. */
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
        if (in_array($assessment?->status, [PayoutRiskAssessment::STATUS_EXPIRED, PayoutRiskAssessment::STATUS_CANCELLED], true)) {
            return ['status' => $assessment->status, 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }

        $country = strtoupper(trim((string) $payout->country_code));
        // Generic payout rows carry their own denomination. Legacy rows resolve
        // their currency from the configured database market, not a shared
        // country-to-currency deployment map.
        $currency = strtoupper(trim((string) $payout->getAttribute('currency_code')));
        if ($currency === '' && $payout instanceof BtcMobileMoneyPayout) {
            $currency = strtoupper((string) (PayoutMarket::query()->where('country_code', $country)->with('currencies')->first()?->currencies?->first()?->currency_code ?? ''));
        }
        $genericAmount = $payout->getAttribute('amount_minor');
        $amount = is_numeric($genericAmount)
            ? (int) $genericAmount
            : ($payout instanceof BtcMobileMoneyPayout ? (int) $payout->payout_xaf : null);
        if ($payout instanceof PayoutTransaction) {
            $amount = (int) $payout->recipient_amount_minor;
        }

        if ($country === '' || $currency === '' || $amount === null) {
            throw ValidationException::withMessages([
                'risk' => 'Payout risk assessment cannot proceed because this market payout does not provide a supported country, currency and amount context.',
            ]);
        }

        $marketPolicy = Schema::hasTable('payout_market_risk_policies')
            ? PayoutMarketRiskPolicy::query()->where('country_code', $country)->where('currency_code', $currency)->first()
            : null;
        $threshold = $marketPolicy
            ? ($marketPolicy->enabled ? $marketPolicy->manual_review_threshold_minor : null)
            : data_get((array) config('customer_kyc.risk.manual_review_thresholds', []), $country.'.'.$currency);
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

        $velocity = $marketPolicy
            ? ($marketPolicy->enabled ? [
                'max_transactions_per_hour' => $marketPolicy->max_transactions_per_hour,
                'max_amount_per_hour' => $marketPolicy->max_amount_per_hour,
            ] : [])
            : (array) data_get((array) config('customer_kyc.risk.velocity_limits', []), $country.'.'.$currency, []);
        $usage = \App\Models\TransactionLimitReservation::query()
            ->where('user_id', $user->getKey())
            ->whereIn('transaction_type', ['btc_layer1_send', 'lightning_send', 'btc_fiat_payout'])
            ->where('denomination', $currency)
            ->where('created_at', '>=', now()->subHour());
        $count = (clone $usage)->count();
        $sum = (int) (clone $usage)->sum('amount');
        $maxCount = (int) ($velocity['max_transactions_per_hour'] ?? 0);
        $maxAmount = (int) ($velocity['max_amount_per_hour'] ?? 0);
        if ($maxCount > 0 && $count > $maxCount) {
            $score += 30;
            $reasons[] = ['code' => 'outgoing_velocity_count', 'message' => 'Outgoing payout count exceeded the configured hourly threshold.', 'observed_count' => $count, 'threshold_count' => $maxCount, 'country_code' => $country, 'currency_code' => $currency];
        }
        if ($maxAmount > 0 && $sum > $maxAmount) {
            $score += 30;
            $reasons[] = ['code' => 'outgoing_velocity_amount', 'message' => 'Outgoing payout amount exceeded the configured hourly threshold.', 'observed_amount_minor' => $sum, 'threshold_amount_minor' => $maxAmount, 'country_code' => $country, 'currency_code' => $currency];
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

        app(ActivityLogger::class)->log('compliance.risk.flagged', $user,
            'A local-fiat payout was flagged for manual compliance review.', [
                'assessment_id' => $assessment->getKey(),
                'transaction_type' => 'btc_fiat_payout',
                'transaction_reference' => $payout->reference,
                'country_code' => $country,
                'currency_code' => $currency,
                'amount_minor' => $amount,
                'risk_score' => $assessment->risk_score,
                'reasons' => $assessment->reasons,
            ]);

        return ['status' => 'pending_review', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
    }

    /**
     * Apply the same configurable risk controls to customer and Developer API
     * Bitcoin Layer 1 and Lightning sends. The payment is still pre-authorization
     * here, so a pending decision prevents TOTP authorization and external send.
     */
    public function assessBitcoinOutgoing(User $user, \App\Models\BitcoinPayout|\App\Models\LightningPayment $transaction, string $transactionType): array
    {
        if (! in_array($transactionType, ['btc_layer1_send', 'lightning_send'], true)) {
            throw new \InvalidArgumentException('Unsupported Bitcoin risk transaction type.');
        }

        $foreignKey = $transaction instanceof \App\Models\BitcoinPayout ? 'bitcoin_payout_id' : 'lightning_payment_id';
        $assessment = PayoutRiskAssessment::query()->where($foreignKey, $transaction->getKey())->first();
        if ($assessment?->status === PayoutRiskAssessment::STATUS_CLEARED) {
            return ['status' => 'cleared', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }
        if ($assessment?->status === PayoutRiskAssessment::STATUS_BLOCKED) {
            throw ValidationException::withMessages(['risk' => 'This outgoing transaction was blocked following compliance review.']);
        }
        if ($assessment?->status === PayoutRiskAssessment::STATUS_PENDING) {
            return ['status' => 'pending_review', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }
        if (in_array($assessment?->status, [PayoutRiskAssessment::STATUS_EXPIRED, PayoutRiskAssessment::STATUS_CANCELLED], true)) {
            return ['status' => $assessment->status, 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
        }

        $user->loadMissing(['kycProfile', 'profile']);
        $country = strtoupper(trim((string) ($user->kycProfile?->residence_country ?: ($user->profile?->country_code ?: config('customer_kyc.country', '')))));
        $amount = $transaction instanceof \App\Models\BitcoinPayout
            ? (int) $transaction->total_debit_sats
            : ((int) $transaction->amount_sats + (int) $transaction->fee_limit_sats);
        if ($country === '' || $amount < 1) {
            throw ValidationException::withMessages(['risk' => 'Outgoing transaction risk assessment requires a valid customer country and satoshi amount.']);
        }

        $reasons = [];
        $score = 0;
        $marketPolicy = Schema::hasTable('payout_market_risk_policies')
            ? PayoutMarketRiskPolicy::query()->where('country_code', $country)->where('currency_code', 'SAT')->first()
            : null;
        $threshold = $marketPolicy
            ? ($marketPolicy->enabled ? $marketPolicy->manual_review_threshold_minor : null)
            : data_get((array) config('customer_kyc.risk.manual_review_thresholds', []), $country.'.SAT');
        if (is_numeric($threshold) && (int) $threshold > 0 && $amount >= (int) $threshold) {
            $score += 50;
            $reasons[] = [
                'code' => 'high_value_bitcoin_send',
                'message' => 'Outgoing Bitcoin amount meets or exceeds the configured country manual-review threshold.',
                'observed_amount_minor' => $amount,
                'threshold_amount_minor' => (int) $threshold,
                'country_code' => $country,
                'currency_code' => 'SAT',
            ];
        }

        $velocity = $marketPolicy
            ? ($marketPolicy->enabled ? [
                'max_transactions_per_hour' => $marketPolicy->max_transactions_per_hour,
                'max_amount_per_hour' => $marketPolicy->max_amount_per_hour,
            ] : [])
            : (array) data_get((array) config('customer_kyc.risk.velocity_limits', []), $country.'.SAT', []);
        $windowStart = now()->subHour();
        $usage = \App\Models\TransactionLimitReservation::query()
            ->where('user_id', $user->getKey())
            ->whereIn('transaction_type', ['btc_layer1_send', 'lightning_send'])
            ->where('denomination', 'SAT')
            ->where('created_at', '>=', $windowStart);
        $count = (clone $usage)->count();
        $sum = (int) (clone $usage)->sum('amount');
        $maxCount = (int) ($velocity['max_transactions_per_hour'] ?? 0);
        $maxAmount = (int) ($velocity['max_amount_per_hour'] ?? 0);
        if ($maxCount > 0 && $count > $maxCount) {
            $score += 30;
            $reasons[] = ['code' => 'outgoing_velocity_count', 'message' => 'Outgoing transaction count exceeded the configured hourly threshold.', 'observed_count' => $count, 'threshold_count' => $maxCount, 'country_code' => $country, 'currency_code' => 'SAT'];
        }
        if ($maxAmount > 0 && $sum > $maxAmount) {
            $score += 30;
            $reasons[] = ['code' => 'outgoing_velocity_amount', 'message' => 'Outgoing transaction amount exceeded the configured hourly threshold.', 'observed_amount_minor' => $sum, 'threshold_amount_minor' => $maxAmount, 'country_code' => $country, 'currency_code' => 'SAT'];
        }

        if ($reasons === []) {
            return ['status' => 'clear', 'risk_score' => 0, 'reasons' => []];
        }

        $assessment = PayoutRiskAssessment::query()->create([
            'bitcoin_payout_id' => $transaction instanceof \App\Models\BitcoinPayout ? $transaction->getKey() : null,
            'lightning_payment_id' => $transaction instanceof \App\Models\LightningPayment ? $transaction->getKey() : null,
            'user_id' => $user->getKey(),
            'country_code' => $country,
            'currency_code' => 'SAT',
            'amount_minor' => $amount,
            'risk_score' => min(100, $score),
            'decision' => 'manual_review',
            'status' => PayoutRiskAssessment::STATUS_PENDING,
            'reasons' => $reasons,
        ]);

        app(ActivityLogger::class)->log('compliance.risk.flagged', $user,
            'An outgoing Bitcoin transaction was flagged for manual compliance review.', [
                'assessment_id' => $assessment->getKey(),
                'transaction_type' => $transactionType,
                'transaction_reference' => $transaction->reference,
                'country_code' => $country,
                'currency_code' => 'SAT',
                'amount_minor' => $amount,
                'risk_score' => $assessment->risk_score,
                'reasons' => $assessment->reasons,
            ]);

        return ['status' => 'pending_review', 'risk_score' => $assessment->risk_score, 'reasons' => $assessment->reasons ?? []];
    }

}
