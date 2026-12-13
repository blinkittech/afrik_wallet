<?php

namespace App\Middleware\Compliance\Policies;

use App\Models\BtcMobileMoneyPayout;
use App\Models\CountryPayoutCompliancePolicy;
use App\Models\CustomerKycProfile;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Evaluates country-specific customer KYC policy and unverified payout limits.
 * This is called inside the payout authorization transaction, before any
 * TOTP consumption, wallet reservation, debit, address generation or invoice.
 */
class CustomerKycEligibilityService
{
    public function assertEligible(User $user, BtcMobileMoneyPayout $payout): array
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

        if (! $verified) {
            $single = $policy?->unverified_single_limit_minor;
            $daily = $policy?->unverified_daily_limit_minor;
            $monthly = $policy?->unverified_monthly_limit_minor;

            // Optional KYC must never mean unlimited unverified payouts.
            // Require all three limits to be explicitly configured.
            if ($single === null || $daily === null || $monthly === null
                || $single < 1 || $daily < 1 || $monthly < 1) {
                throw ValidationException::withMessages([
                    'compliance' => 'Payouts without KYC are not enabled for this country until unverified transaction limits are configured.',
                ]);
            }

            // The current mobile-money payout product is Cameroon/XAF. Future market
            // payout products must expose amount_minor and currency_code.
            $currencyMap = (array) config('middleware.market.currency_by_country', []);
            $currency = strtoupper((string) ($policy?->currency_code ?: ($currencyMap[$country] ?? '')));
            if ($currency === '' || ($country !== 'CM' && ! is_numeric($payout->getAttribute('amount_minor')))) {
                throw ValidationException::withMessages(['compliance' => 'Unverified payout limits are not configured for this country and currency.']);
            }
            $amount = is_numeric($payout->getAttribute('amount_minor'))
                ? (int) $payout->getAttribute('amount_minor')
                : (int) $payout->payout_xaf;
            if ($amount > $single) {
                throw ValidationException::withMessages(['amount' => 'This payout exceeds the limit for customers without verified KYC.']);
            }

            $now = now();
            $base = BtcMobileMoneyPayout::query()
                ->where('user_id', $user->getKey())
                ->where('country_code', $country)
                ->whereKeyNot($payout->getKey())
                ->whereIn('status', [
                    BtcMobileMoneyPayout::STATUS_PROCESSING,
                    BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                    BtcMobileMoneyPayout::STATUS_SETTLED,
                    BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
                    BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                ]);

            $dailyTotal = (int) (clone $base)->where('created_at', '>=', $now->copy()->startOfDay())->sum('payout_xaf');
            if ($dailyTotal + $amount > $daily) {
                throw ValidationException::withMessages(['amount' => 'This payout would exceed your daily limit for customers without verified KYC.']);
            }

            $monthlyTotal = (int) (clone $base)->where('created_at', '>=', $now->copy()->startOfMonth())->sum('payout_xaf');
            if ($monthlyTotal + $amount > $monthly) {
                throw ValidationException::withMessages(['amount' => 'This payout would exceed your monthly limit for customers without verified KYC.']);
            }
        }

        $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
            ->assess($user, $payout);
        if (($risk['status'] ?? null) === 'pending_review') {
            if ($payout->status !== BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW) {
                $payout->forceFill(['status' => BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW])->save();
            }
            return ['country_code' => $country, 'kyc_required' => $kycRequired,
                'kyc_verified' => $verified, 'kyc_status' => $profile?->status ?? 'not_started',
                'unverified' => ! $verified, 'risk_status' => 'pending_review'];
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
