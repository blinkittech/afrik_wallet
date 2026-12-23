<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CountryPayoutCompliancePolicy;
use App\Models\CustomerKycProfile;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Compliance\Limits\SharedTransactionLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerTransactionLimitsController extends Controller
{
    public function show(Request $request, SharedTransactionLimitService $limits): JsonResponse
    {
        $user = $request->user()->loadMissing(['profile', 'kycProfile']);
        $kyc = $user->kycProfile;
        $country = strtoupper((string) ($kyc?->residence_country ?: ($user->profile?->country_code ?: config('customer_kyc.country', 'CM'))));
        $countryPolicy = CountryPayoutCompliancePolicy::query()->where('country_code', $country)->first();
        $mandatoryCountries = array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', []));
        $kycRequired = in_array($country, $mandatoryCountries, true)
            || ($countryPolicy?->kyc_required ?? (bool) config('customer_kyc.payout_policy.kyc_required', true));
        $verified = $kyc?->isVerified() ?? false;

        $bitcoinPayoutsEnabled = (bool) config('bitcoin.payouts.enabled', false);
        $bitcoinBroadcastAvailable = $bitcoinPayoutsEnabled
            && (bool) config('bitcoin.payouts.broadcast_enabled', false)
            && ! (bool) config('bitcoin.payouts.execution_hold', true);
        $lightningEnabled = (bool) config('bitcoin.lightning.enabled', false);
        $fiatPayoutsEnabled = (bool) config('services.fiat_payouts.enabled', false)
            && PayoutProviderRegistry::defaultEnabled();

        $btcLayer1 = $limits->snapshot($user, 'btc_layer1_send', 'SAT', $country);
        $btcLayer1['operational_availability'] = [
            'enabled' => $bitcoinPayoutsEnabled,
            'can_prepare' => $bitcoinPayoutsEnabled,
            'can_execute' => $bitcoinBroadcastAvailable,
            'execution_hold' => (bool) config('bitcoin.payouts.execution_hold', true),
            'blocked_reason' => $bitcoinPayoutsEnabled ? null : 'bitcoin_payouts_disabled',
        ];

        $lightning = $limits->snapshot($user, 'lightning_send', 'SAT', $country);
        $lightning['operational_availability'] = [
            'enabled' => $lightningEnabled,
            'can_prepare' => $lightningEnabled,
            'can_execute' => $lightningEnabled,
            'network' => (string) config('bitcoin.lightning.network', ''),
            'blocked_reason' => $lightningEnabled ? null : 'lightning_disabled',
        ];

        $items = [$btcLayer1, $lightning];

        $currencyMap = (array) config('middleware.market.currency_by_country', []);
        $currency = strtoupper((string) ($countryPolicy?->currency_code ?: ($currencyMap[$country] ?? '')));
        if ($currency !== '' && preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $marketCurrency = \App\Models\PayoutMarket::query()
                ->with(['currencies' => fn ($query) => $query->where('currency_code', $currency)->where('enabled', true)->orderBy('routing_priority')])
                ->where('country_code', $country)
                ->first()?->currencies?->first();
            $adapterIdentifier = $marketCurrency?->adapter_identifier ?: PayoutProviderRegistry::defaultIdentifier();
            $fiat = $limits->snapshot($user, 'btc_fiat_payout', $currency, $country, $adapterIdentifier);
            $fiat['kyc_policy'] = [
                'required' => $kycRequired,
                'verified' => $verified,
                'unverified_single_limit_minor' => $countryPolicy?->unverified_single_limit_minor,
                'unverified_daily_limit_minor' => $countryPolicy?->unverified_daily_limit_minor,
                'unverified_monthly_limit_minor' => $countryPolicy?->unverified_monthly_limit_minor,
                'legacy_limit_fields_deprecated' => true,
            ];
            $fiat['operational_availability'] = [
                'enabled' => $fiatPayoutsEnabled,
                'can_prepare' => $fiatPayoutsEnabled,
                'can_execute' => $fiatPayoutsEnabled,
                'provider' => PayoutProviderRegistry::defaultIdentifier(),
                'blocked_reason' => $fiatPayoutsEnabled ? null : 'fiat_payout_provider_unavailable',
            ];

            if ($kyc && in_array($kyc->status, [CustomerKycProfile::STATUS_SUSPENDED, CustomerKycProfile::STATUS_REVOKED], true)) {
                $fiat['eligible'] = false;
                $fiat['blocked_reason'] = 'kyc_suspended_or_revoked';
            } elseif ($kycRequired && ! $verified) {
                $fiat['eligible'] = false;
                $fiat['blocked_reason'] = 'kyc_verification_required';
            }

            $items[] = $fiat;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'country_code' => $country,
                'kyc_status' => $kyc?->status ?? 'not_started',
                'account_status' => $user->account_status ?? \App\Models\User::ACCOUNT_ACTIVE,
                'kyc_verified' => $verified,
                'transaction_limits' => $items,
                'authorization_rechecked' => true,
                'notice' => 'This is an informational snapshot. Current policy, risk review, available balance and authorization are checked again when a transaction is prepared or authorized.',
            ],
        ]);
    }
}
