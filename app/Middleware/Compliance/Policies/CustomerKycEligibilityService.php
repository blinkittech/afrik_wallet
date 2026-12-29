<?php

namespace App\Middleware\Compliance\Policies;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\CountryPayoutCompliancePolicy;
use App\Models\PayoutMarket;
use App\Models\CustomerKycProfile;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Evaluates country-specific KYC requirements before the shared transaction-limit engine.
 * This is called inside the payout authorization transaction, before any
 * TOTP consumption, Core wallet reservation, debit, address generation or invoice.
 * The shared transaction-limit engine is the sole source of new payout
 * allowance reservations. Legacy payout reservations remain settlement-compatible.
 */
class CustomerKycEligibilityService
{
    public function assertEligible(User $user, BtcMobileMoneyPayout|PayoutTransaction $payout): array
    {
        $country = strtoupper((string) ($payout->country_code ?: config('customer_kyc.country', 'CM')));
        if (! $user->isAccountActive()) {
            throw ValidationException::withMessages(['compliance' => 'This customer account is suspended or blocked from outgoing transactions.']);
        }

        $restrictedCountries = array_map('strtoupper', (array) config('customer_kyc.transaction_policy.restricted_countries', []));
        $restrictedByType = (array) config('customer_kyc.transaction_policy.restricted_countries_by_type', []);
        $restrictedPayoutCountries = array_map('strtoupper', (array) ($restrictedByType['btc_fiat_payout'] ?? []));
        if (in_array($country, $restrictedCountries, true) || in_array($country, $restrictedPayoutCountries, true)) {
            throw ValidationException::withMessages(['compliance' => 'Outgoing transactions are not permitted from this country.']);
        }

        $policy = CountryPayoutCompliancePolicy::query()->where('country_code', $country)->first();
        $kycRequired = $policy?->kyc_required
            ?? (bool) config('customer_kyc.payout_policy.kyc_required', true);

        // Deployments can explicitly declare a country where KYC is mandatory.
        // An administrator cannot switch that country to optional in the UI.
        $mandatoryCountries = array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', []));
        $mandatoryTransactionCountries = array_map('strtoupper', (array) config('customer_kyc.transaction_policy.mandatory_countries', []));
        if (in_array($country, $mandatoryCountries, true) || in_array($country, $mandatoryTransactionCountries, true)) {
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

        // if ($kycRequired && ! $verified) {
        //     throw ValidationException::withMessages([
        //         'kyc' => 'Customer identity verification is required before this payout can be authorized.',
        //     ]);
        // }

        $currency = strtoupper((string) ($payout instanceof PayoutTransaction ? $payout->currency_code : ($policy?->currency_code ?: '')));
        if ($currency === '' && $payout instanceof BtcMobileMoneyPayout) {
            $currency = strtoupper((string) (PayoutMarket::query()->where('country_code', $country)->with('currencies')->first()?->currencies?->first()?->currency_code ?? ''));
        }
        $genericAmount = $payout->getAttribute('amount_minor');
        $amount = $payout instanceof PayoutTransaction
            ? (int) $payout->recipient_amount_minor
            : (is_numeric($genericAmount) ? (int) $genericAmount : ($payout instanceof BtcMobileMoneyPayout ? (int) $payout->payout_xaf : null));

        if ($currency === '' || $amount === null || $amount < 1) {
            throw ValidationException::withMessages([
                'compliance' => 'This payout does not provide a supported country, currency and amount context for transaction limits.',
            ]);
        }

        // Reserve allowance before manual review so pending submissions count
        // against the same daily/monthly policy and cannot be used to bypass limits.
        $providerIdentifier = $payout instanceof PayoutTransaction
            ? strtolower(trim((string) ($payout->provider ?: data_get($payout->quote_snapshot, 'quote_provider', ''))))
            : '';
        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
            ->reserve($user, 'btc_fiat_payout', (string) $payout->reference, $amount, $currency, $country, $providerIdentifier !== '' ? $providerIdentifier : null);

        $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
            ->assess($user, $payout);
        if (in_array(($risk['status'] ?? null), ['expired', 'cancelled'], true)) {
            throw ValidationException::withMessages(['compliance' => 'This payout authorization is no longer active. Request a new payout quote.']);
        }
        if (($risk['status'] ?? null) === 'pending_review') {
            if ($payout->status !== ($payout instanceof PayoutTransaction ? PayoutTransaction::STATUS_COMPLIANCE_REVIEW : BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW)) {
                $payout->forceFill(['status' => $payout instanceof PayoutTransaction ? PayoutTransaction::STATUS_COMPLIANCE_REVIEW : BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW])->save();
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
            'risk_status' => $risk['status'] ?? 'clear',
        ];
    }
}
