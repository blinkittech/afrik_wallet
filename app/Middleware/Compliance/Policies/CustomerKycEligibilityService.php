<?php

namespace App\Middleware\Compliance\Policies;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\CountryPayoutCompliancePolicy;
use App\Models\CustomerKycProfile;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Evaluates country-specific customer KYC policy and unverified payout limits.
 * This is called inside the payout authorization transaction, before any
 * TOTP consumption, Core wallet reservation, debit, address generation or invoice.
 * Optional-KYC allowance reservations are persisted here after risk clearance.
 */
class CustomerKycEligibilityService
{
    public function assertEligible(User $user, BtcMobileMoneyPayout|PayoutTransaction $payout): array
    {
        $country = strtoupper((string) ($payout->country_code ?: config('customer_kyc.country', 'CM')));
        $policy = CountryPayoutCompliancePolicy::query()->where('country_code', $country)->first();
        $kycRequired = $policy?->kyc_required
            ?? (bool) config('customer_kyc.payout_policy.kyc_required', true);

        // Deployments can explicitly declare a country where KYC is mandatory.
        // An administrator cannot switch that country to optional in the UI.
        $mandatoryCountries = array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', []));
        if (in_array($country, $mandatoryCountries, true)) {
            $kycRequired = true;
        }

        $profile = $user->kycProfile()->first();

        // Suspension and revocation are explicit risk controls. They block payouts
        // even when a country has opted into limited KYC-optional payouts.
        if ($profile && in_array($profile->status, [
            CustomerKycProfile::STATUS_SUSPENDED,
            CustomerKycProfile::STATUS_REVOKED,
        ], true)) {
            throw ValidationException::withMessages([
                'compliance' => 'Payout access is restricted. Please contact support.',
            ]);
        }

        $verified = $profile?->isVerified() ?? false;

        if ($kycRequired && ! $verified) {
            throw ValidationException::withMessages([
                'kyc' => 'Customer identity verification is required before this payout can be authorized.',
            ]);
        }

        $currencyMap = (array) config('middleware.market.currency_by_country', []);
        $currency = strtoupper((string) ($payout instanceof PayoutTransaction ? $payout->currency_code : ($policy?->currency_code ?: ($currencyMap[$country] ?? ''))));
        $genericAmount = $payout->getAttribute('amount_minor');
        $amount = $payout instanceof PayoutTransaction
            ? (int) $payout->recipient_amount_minor
            : (is_numeric($genericAmount) ? (int) $genericAmount : (($country === 'CM' && $currency === 'XAF') ? (int) $payout->payout_xaf : null));

        if ($currency === '' || $amount === null || $amount < 1) {
            throw ValidationException::withMessages([
                'compliance' => 'This payout does not provide a supported country, currency and amount context for transaction limits.',
            ]);
        }

        if (! $verified) {
            $single = $policy?->unverified_single_limit_minor;
            $daily = $policy?->unverified_daily_limit_minor;
            $monthly = $policy?->unverified_monthly_limit_minor;
            if ($single === null || $daily === null || $monthly === null
                || $single < 1 || $daily < 1 || $monthly < 1) {
                throw ValidationException::withMessages([
                    'compliance' => 'Payouts without KYC are not enabled for this country until all unverified limits are configured.',
                ]);
            }
        }

        $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
            ->assess($user, $payout);
        if (($risk['status'] ?? null) === 'pending_review') {
            if ($payout->status !== ($payout instanceof PayoutTransaction ? PayoutTransaction::STATUS_COMPLIANCE_REVIEW : BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW)) {
                $payout->forceFill(['status' => $payout instanceof PayoutTransaction ? PayoutTransaction::STATUS_COMPLIANCE_REVIEW : BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW])->save();
            }
            return ['country_code' => $country, 'kyc_required' => $kycRequired,
                'kyc_verified' => $verified, 'kyc_status' => $profile?->status ?? 'not_started',
                'unverified' => ! $verified, 'risk_status' => 'pending_review'];
        }

        // Shared policy engine applies to both verified and unverified customers.
        // Keep the legacy country-specific reservation during the compatibility
        // period for unverified payouts, so existing reconciliation remains intact.
        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
            ->reserve($user, 'btc_fiat_payout', (string) $payout->reference, $amount, $currency, $country);

        if (! $verified) {
            app(\App\Middleware\Compliance\Limits\PayoutLimitReservationService::class)
                ->reserve($user, $payout, $country, $currency, $amount, (int) $single, (int) $daily, (int) $monthly);
        }

        return [
            'country_code' => $country,
            'kyc_required' => $kycRequired,
            'kyc_verified' => $verified,
            'kyc_status' => $profile?->status ?? 'not_started',
            'unverified' => ! $verified,
        ];
    }
}
