<?php

namespace App\Middleware\Payments\Payouts;

use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Middleware\Pricing\UsdXafRateService;
use App\Middleware\Pricing\IntegerMoney;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;


use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BtcLocalFiatQuoteService
{
    public function __construct(
        private readonly BitcoinUsdMarketPriceService $marketPrice,
        private readonly UsdXafRateService $fxRates,
    ) {}

    /** Return current BTC/USD and USD/XAF rates without requiring an amount. */
    public function rates(): array
    {
        return $this->rateSnapshot();
    }

    /** Return a non-persistent, current estimate for the live form preview. */
    public function preview(string $amountMode, string $amount): array
    {
        return $this->calculate($amountMode, $amount);
    }

    /** Create the immutable quote from a fresh server-side rate snapshot. */
    public function create(
        User $user,
        string $operator,
        string $phone,
        string $amountMode,
        string $amount,
        string $walletSource = 'onchain',
        string $fundingSource = 'internal',
        array $sourceMetadata = [],
        ?string $idempotencyKey = null
    ): BtcMobileMoneyPayout {
        $this->assertEnabled();

        $walletSource = strtolower(trim($walletSource));
        $fundingSource = strtolower(trim($fundingSource));

        if (! in_array($walletSource, ['onchain', 'lightning'], true)) {
            throw ValidationException::withMessages([
                'wallet_source' => 'Choose the on-chain or Lightning wallet.',
            ]);
        }

        if (! in_array($fundingSource, ['internal', 'external'], true)) {
            throw ValidationException::withMessages([
                'funding_source' => 'Choose internal wallet balance or external payment.',
            ]);
        }

        if ($walletSource === 'lightning' && ! (bool) config('bitcoin.lightning.enabled', false)) {
            throw ValidationException::withMessages([
                'wallet_source' => 'Lightning funding is currently unavailable.',
            ]);
        }

        $operator = strtoupper($operator);
        if (! in_array($operator, ['MTN', 'ORANGE'], true)) {
            throw ValidationException::withMessages([
                'operator' => 'Choose MTN or Orange Mobile Money.',
            ]);
        }

        $phone = preg_replace('/[\s()+-]/', '', $phone);
        if (! preg_match('/^2376\d{8}$/', $phone)) {
            throw ValidationException::withMessages([
                'phone' => 'Enter a valid Cameroon mobile number including country code 237.',
            ]);
        }

        $quote = $this->calculate($amountMode, $amount);
        $network = $walletSource === 'lightning'
            ? (string) config('bitcoin.lightning.network')
            : (string) config('bitcoin.network');
        if ($network === '') {
            throw ValidationException::withMessages([
                'wallet_source' => 'The selected Bitcoin wallet network is not configured.',
            ]);
        }
        $wallet = Wallet::query()
            ->where('user_id', $user->getKey())
            ->where('asset', 'BTC')
            ->where('network', $network)
            ->where('status', 'active')
            ->first();

        if (! $wallet) {
            throw ValidationException::withMessages([
                'amount' => 'Your active Bitcoin wallet is not available.',
            ]);
        }

        // Quote validity is runtime-configurable within the validated policy bounds.
        // External on-chain/Lightning payment windows are managed separately.
        $ttl = $this->quoteTtlSeconds();
        $btcRetrievedAt = $quote['btc_usd_retrieved_at'];
        $fxRetrievedAt = $quote['usd_xaf_retrieved_at'];

        return DB::transaction(function () use (
            $user,
            $wallet,
            $operator,
            $phone,
            $walletSource,
            $fundingSource,
            $quote,
            $btcRetrievedAt,
            $fxRetrievedAt,
            $ttl,
            $sourceMetadata,
            $idempotencyKey,
            $network
        ): BtcMobileMoneyPayout {
            $reference = 'AFM-' . Str::upper(Str::random(18));
            $idempotencyKey ??= (string) Str::uuid();
            $countryCode = strtoupper((string) config('customer_kyc.country', 'CM'));
            $quoteExpiresAt = now()->addSeconds($ttl);
            $challengeExpiresAt = now()->addSeconds($ttl);

            $metadata = array_merge([
                'btc_usd_retrieved_at' => $btcRetrievedAt,
                'usd_xaf_retrieved_at' => $fxRetrievedAt,
                'quote_precision' => 'BTC/USD cents; USD/XAF milli-units; integer XAF and satoshis',
                'input_mode' => $quote['input_mode'],
                'requested_xaf' => $quote['requested_xaf'],
                'market_xaf_per_btc' => $quote['market_xaf_per_btc'],
                'rate_markup_xaf_per_btc' => $quote['rate_markup_xaf_per_btc'],
                'adjusted_xaf_per_btc' => $quote['xaf_per_btc'],
            ], $sourceMetadata);

            $payout = BtcMobileMoneyPayout::create([
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->id,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'network' => $network,
                'country_code' => $countryCode,
                'wallet_source' => $walletSource,
                'operator' => $operator,
                'recipient_phone' => $phone,
                'funding_source' => $fundingSource,
                'funding_status' => $fundingSource === 'external' ? 'awaiting_authorization' : 'not_required',
                'input_mode' => $quote['input_mode'],
                'requested_xaf' => $quote['requested_xaf'],
                'amount_sats' => $quote['amount_sats'],
                'btc_usd_cents' => $quote['btc_usd_cents'],
                'usd_xaf_milli' => $quote['usd_xaf_milli'],
                'xaf_per_btc' => $quote['xaf_per_btc'],
                'gross_xaf' => $quote['gross_xaf'],
                'provider_fee_xaf' => $quote['provider_fee_xaf'],
                'platform_fee_xaf' => $quote['platform_fee_xaf'],
                'payout_xaf' => $quote['payout_xaf'],
                'btc_price_source' => $quote['btc_price_source'],
                'fx_rate_source' => $quote['fx_rate_source'],
                'rate_retrieved_at' => Carbon::parse($btcRetrievedAt),
                'quote_expires_at' => $quoteExpiresAt,
                'status' => BtcMobileMoneyPayout::STATUS_PENDING_2FA,
                'challenge_expires_at' => $challengeExpiresAt,
                'metadata' => $metadata,
            ]);

            // The canonical provider-neutral record is created in the same
            // transaction as the legacy compatibility record. Dispatch must
            // never manufacture or infer this record after funds are reserved.
            PayoutTransaction::create([
                'legacy_btc_mobile_money_payout_id' => $payout->id,
                'user_id' => $payout->user_id,
                'wallet_id' => $payout->wallet_id,
                'reference' => $payout->reference,
                'idempotency_key' => $payout->idempotency_key,
                'network' => $payout->network,
                'country_code' => $countryCode,
                'currency_code' => 'XAF',
                'payout_rail' => 'mobile_money',
                'operator' => $operator,
                'recipient_reference' => $phone,
                'recipient_details' => ['phone' => $phone],
                'wallet_source' => $walletSource,
                'funding_source' => $fundingSource,
                'funding_status' => $payout->funding_status,
                'funding_metadata' => [
                    'source_metadata' => $sourceMetadata,
                ],
                'amount_sats' => $quote['amount_sats'],
                'gross_amount_minor' => $quote['gross_xaf'],
                'recipient_amount_minor' => $quote['payout_xaf'],
                'provider_fee_minor' => $quote['provider_fee_xaf'],
                'platform_fee_minor' => $quote['platform_fee_xaf'],
                'quote_snapshot' => [
                    'btc_usd_cents' => $quote['btc_usd_cents'],
                    'usd_xaf_milli' => $quote['usd_xaf_milli'],
                    'xaf_per_btc' => $quote['xaf_per_btc'],
                    'btc_price_source' => $quote['btc_price_source'],
                    'fx_rate_source' => $quote['fx_rate_source'],
                    'input_mode' => $quote['input_mode'],
                    'requested_amount_minor' => $quote['requested_xaf'],
                    'market_xaf_per_btc' => $quote['market_xaf_per_btc'],
                    'rate_markup_xaf_per_btc' => $quote['rate_markup_xaf_per_btc'],
                ],
                'rate_retrieved_at' => Carbon::parse($btcRetrievedAt),
                'quote_expires_at' => $quoteExpiresAt,
                'status' => $payout->status,
                'challenge_expires_at' => $challengeExpiresAt,
                'challenge_attempts' => 0,
                'metadata' => $metadata,
            ]);

            return $payout;
        }, 3);
    }

    /**
     * Create a provider-neutral canonical quote for the currently enabled
     * Cameroon/XAF/Mobile Money corridor. No legacy payout row is created.
     * The method deliberately rejects other markets until their pricing,
     * recipient validation and provider capabilities are implemented.
     */
    public function createCanonical(
        User $user,
        string $operator,
        string $phone,
        string $amountMode,
        string $amount,
        string $walletSource = 'onchain',
        string $fundingSource = 'internal',
        array $sourceMetadata = [],
        ?string $idempotencyKey = null
    ): PayoutTransaction {
        if (! (bool) config('services.fiat_payouts.enabled', false)) {
            throw ValidationException::withMessages(['amount' => 'Fiat payouts are currently disabled.']);
        }
        if (strtoupper((string) config('customer_kyc.country', 'CM')) !== 'CM') {
            throw ValidationException::withMessages(['country_code' => 'The active customer payout market is not configured for Cameroon.']);
        }
        $walletSource = strtolower(trim($walletSource));
        $fundingSource = strtolower(trim($fundingSource));
        if (! in_array($walletSource, ['onchain', 'lightning'], true)
            || ! in_array($fundingSource, ['internal'], true)) {
            throw ValidationException::withMessages(['funding_source' => 'Canonical payout quotes currently support internal BTC wallet funding. External funding remains on the established Mobile Money workflow.']);
        }
        if ($walletSource === 'lightning' && ! (bool) config('bitcoin.lightning.enabled', false)) {
            throw ValidationException::withMessages(['wallet_source' => 'Lightning funding is currently unavailable.']);
        }

        $operator = strtoupper(trim($operator));
        if (! in_array($operator, ['MTN', 'ORANGE'], true)) {
            throw ValidationException::withMessages(['operator' => 'Choose MTN or Orange Mobile Money.']);
        }
        $phone = preg_replace('/[\s()+-]/', '', $phone);
        if (! preg_match('/^2376\d{8}$/', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid Cameroon mobile number including country code 237.']);
        }

        $quote = $this->calculate($amountMode, $amount, false);
        $network = $walletSource === 'lightning'
            ? (string) config('bitcoin.lightning.network')
            : (string) config('bitcoin.network');
        if ($network === '') {
            throw ValidationException::withMessages(['wallet_source' => 'The selected Bitcoin wallet network is not configured.']);
        }
        $wallet = Wallet::query()->where('user_id', $user->getKey())->where('asset', 'BTC')
            ->where('network', $network)->where('status', 'active')->first();
        if (! $wallet) {
            throw ValidationException::withMessages(['amount' => 'Your active Bitcoin wallet is not available.']);
        }

        $reference = 'AFP-' . Str::upper(Str::random(18));
        $idempotencyKey ??= (string) Str::uuid();
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'The idempotency key must be a UUID.']);
        }
        $expiresAt = now()->addSeconds($this->quoteTtlSeconds());
        $snapshot = [
            'source' => 'central_pricing',
            'btc_usd_cents' => $quote['btc_usd_cents'],
            'usd_xaf_milli' => $quote['usd_xaf_milli'],
            'xaf_per_btc' => $quote['xaf_per_btc'],
            'btc_price_source' => $quote['btc_price_source'],
            'fx_rate_source' => $quote['fx_rate_source'],
            'input_mode' => $quote['input_mode'],
            'requested_amount_minor' => $quote['requested_xaf'],
            'market_xaf_per_btc' => $quote['market_xaf_per_btc'],
            'rate_markup_xaf_per_btc' => $quote['rate_markup_xaf_per_btc'],
            'btc_usd_retrieved_at' => $quote['btc_usd_retrieved_at'],
            'usd_xaf_retrieved_at' => $quote['usd_xaf_retrieved_at'],
        ];
        $quoteRequest = new \App\Middleware\Payments\ValueObjects\PayoutQuoteRequest(
            'CM', 'XAF', 'mobile_money', $operator, $phone,
            strtoupper($amountMode) === 'BTC' ? (int) $quote['amount_sats'] : (int) $quote['requested_xaf'],
            strtoupper($amountMode) === 'BTC' ? 'BTC' : 'XAF', $network, $reference
        );

        // Resolve the actual corridor before persisting the quote. This checks
        // global deployment controls, provider enablement and rail capability.
        $candidate = new PayoutTransaction([
            'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => $operator,
        ]);
        $provider = app(\App\Middleware\Payments\Payouts\PayoutCorridorResolver::class)->resolve($candidate);
        $normalizedQuote = $provider instanceof \App\Middleware\Contracts\Providers\PayoutQuoteProvider
            ? $provider->quote($quoteRequest)
            : new \App\Middleware\Payments\ValueObjects\PayoutQuote(
                'XAF', (int) $quote['gross_xaf'], (int) $quote['payout_xaf'],
                (int) $quote['provider_fee_xaf'], (int) $quote['platform_fee_xaf'],
                null, $expiresAt->toDateTimeImmutable(), $snapshot
            );
        if (strtoupper($normalizedQuote->currencyCode) !== 'XAF'
            || $normalizedQuote->recipientAmountMinor < 1
            || $normalizedQuote->grossAmountMinor !== ($normalizedQuote->recipientAmountMinor
                + $normalizedQuote->providerFeeMinor + $normalizedQuote->platformFeeMinor)) {
            throw new RuntimeException('The selected provider returned an invalid XAF payout quote.');
        }
        if ($normalizedQuote->expiresAt !== null) {
            $providerExpiry = Carbon::parse($normalizedQuote->expiresAt);
            if ($providerExpiry->isPast()) {
                throw new RuntimeException('The selected provider returned an expired payout quote.');
            }
            if ($providerExpiry->lt($expiresAt)) {
                $expiresAt = $providerExpiry;
            }
        }

        return DB::transaction(function () use ($user, $wallet, $operator, $phone, $walletSource, $quote, $snapshot, $normalizedQuote, $quoteRequest, $provider, $reference, $idempotencyKey, $network, $expiresAt, $sourceMetadata): PayoutTransaction {
            $existing = PayoutTransaction::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                if ((string) $existing->user_id !== (string) $user->getKey()) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key has already been used.']);
                }
                if (($existing->metadata['user_api']['request_hash'] ?? null) !== ($sourceMetadata['user_api']['request_hash'] ?? null)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used with a different quote request.']);
                }
                return $existing;
            }
            return PayoutTransaction::query()->create([
                'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
                'reference' => $reference, 'idempotency_key' => $idempotencyKey,
                'network' => $network, 'country_code' => 'CM', 'currency_code' => 'XAF',
                'payout_rail' => 'mobile_money', 'operator' => $operator,
                'recipient_reference' => $phone, 'recipient_details' => ['phone' => $phone],
                'wallet_source' => $walletSource, 'funding_source' => 'internal',
                'funding_status' => 'not_required', 'amount_sats' => (int) $quote['amount_sats'],
                'gross_amount_minor' => $normalizedQuote->grossAmountMinor,
                'recipient_amount_minor' => $normalizedQuote->recipientAmountMinor,
                'provider_fee_minor' => $normalizedQuote->providerFeeMinor,
                'platform_fee_minor' => $normalizedQuote->platformFeeMinor,
                'quote_snapshot' => array_merge($snapshot, [
                    'source_metadata' => $sourceMetadata,
                    'quote_request' => [
                        'country_code' => $quoteRequest->countryCode,
                        'currency_code' => $quoteRequest->currencyCode,
                        'payout_rail' => $quoteRequest->payoutRail,
                        'operator' => $quoteRequest->operator,
                        'amount' => $quoteRequest->amount,
                        'amount_currency' => $quoteRequest->amountCurrency,
                        'network' => $quoteRequest->network,
                    ],
                    'quote_provider' => $provider->identifier(),
                    'provider_quote_reference' => $normalizedQuote->providerQuoteReference,
                    'provider_quote_metadata' => $normalizedQuote->metadata,
                ]),
                'rate_retrieved_at' => Carbon::parse($quote['btc_usd_retrieved_at']),
                'quote_expires_at' => $expiresAt, 'status' => PayoutTransaction::STATUS_PENDING_2FA,
                'challenge_expires_at' => $expiresAt, 'challenge_attempts' => 0,
                'metadata' => array_merge($sourceMetadata, ['quote_contract' => 'provider_neutral_v1']),
            ]);
        }, 3);
    }

    /**
     * Create an immutable quote for any fully configured market corridor.
     * This path writes only the provider-neutral PayoutTransaction record.
     * It never writes customer balances or bypasses core authorization,
     * reservation, ledger settlement, or provider reconciliation services.
     */
    public function createCanonicalForCorridor(
        User $user,
        string $countryCode,
        string $currencyCode,
        string $payoutRail,
        string $operator,
        ?string $recipientReference,
        array $recipientDetails,
        string $amountMode,
        string $amount,
        string $walletSource = 'onchain',
        array $sourceMetadata = [],
        ?string $idempotencyKey = null,
    ): PayoutTransaction {
        if (! (bool) config('services.fiat_payouts.enabled', false)) {
            throw ValidationException::withMessages(['amount' => 'Fiat payouts are currently disabled.']);
        }

        $markets = app(\App\Middleware\Capabilities\PayoutMarketRegistry::class);
        $market = $markets->market($countryCode, $currencyCode, $payoutRail);
        $operator = strtoupper(trim($operator));
        $provider = $markets->resolveProvider($countryCode, $currencyCode, $payoutRail, $operator);
        [$recipientReference, $recipientDetails] = $markets->validateRecipient(
            $market,
            $recipientDetails,
            $recipientReference
        );

        $walletSource = strtolower(trim($walletSource));
        if (! in_array($walletSource, ['onchain', 'lightning'], true)) {
            throw ValidationException::withMessages([
                'wallet_source' => 'Choose the on-chain or Lightning wallet.',
            ]);
        }
        if ($walletSource === 'lightning' && ! (bool) config('bitcoin.lightning.enabled', false)) {
            throw ValidationException::withMessages([
                'wallet_source' => 'Lightning payouts are currently unavailable.',
            ]);
        }

        $currency = $market['currency_code'];
        $exponent = (int) $market['minor_unit_exponent'];
        $mode = strtoupper(trim($amountMode));
        if (! in_array($mode, ['BTC', $currency], true)) {
            throw ValidationException::withMessages([
                'amount_mode' => "Enter either BTC or {$currency}.",
            ]);
        }

        $btc = $this->marketPrice->getBtcUsd();
        if (! is_array($btc) || ! isset($btc['rate']) || ($btc['is_stale'] ?? true)) {
            throw ValidationException::withMessages(['amount' => 'A fresh BTC/USD market price is unavailable. Please try again.']);
        }
        $fx = app(\App\Middleware\Pricing\FiatExchangeRateService::class)->getRate($currency, $market['country_code'], $market['adapter_identifier'] ?? null);
        $btcUsdCents = IntegerMoney::decimalToScaled((string) $btc['rate'], 2);
        $usdCurrencyMilli = (int) $fx['rate_milli'];
        $scale = 10 ** $exponent;
        if ($btcUsdCents <= 0 || $usdCurrencyMilli <= 0
            || $btcUsdCents > intdiv(PHP_INT_MAX, $usdCurrencyMilli)) {
            throw new RuntimeException('The current exchange rates exceed supported calculation limits.');
        }

        $rateNumerator = $btcUsdCents * $usdCurrencyMilli;
        if ($rateNumerator > intdiv(PHP_INT_MAX - 50_000, $scale)) {
            throw new RuntimeException('The current exchange rate exceeds supported calculation limits.');
        }
        $marketMinorPerBtc = intdiv(($rateNumerator * $scale) + 50_000, 100_000);
        $markup = max(0, (int) ($market['rail']['rate_markup_minor_per_btc'] ?? 0));
        if ($marketMinorPerBtc <= 0 || $marketMinorPerBtc > PHP_INT_MAX - $markup) {
            throw new RuntimeException('The adjusted exchange rate is invalid.');
        }
        $minorPerBtc = $marketMinorPerBtc + $markup;

        $adminRate = app(\App\Services\Payouts\PayoutMarketConfigurationService::class)->rate($currency, $market['country_code'], $market['adapter_identifier'] ?? null);
        // The CamPay Cameroon XAF mobile-money charge is assessed on the
        // recipient's target amount and added on top. It must never reduce what
        // the beneficiary receives. Other providers retain their existing fee
        // configuration and are not affected by this corridor-specific policy.
        $isCamPayCameroonXaf = strtolower((string) $provider->identifier()) === 'campay'
            && $market['country_code'] === 'CM'
            && $currency === 'XAF'
            && $market['payout_rail'] === 'mobile_money';
        $providerBps = $isCamPayCameroonXaf
            ? max(0, min(5_000, (int) config('services.fiat_payouts.campay_provider_fee_bps', 150)))
            : ($adminRate !== null
                ? 0
                : max(0, min(5_000, (int) ($market['rail']['provider_fee_bps'] ?? 0))));
        $platformBps = $adminRate !== null
            ? max(0, min(9_999, (int) $adminRate['transaction_charge_bps']))
            : max(0, min(5_000, (int) ($market['rail']['platform_fee_bps'] ?? 0)));
        $fixedChargeMinor = $adminRate !== null
            ? max(0, (int) ($adminRate['fixed_charge_minor'] ?? 0))
            : 0;
        if ($platformBps >= 10_000
            || (! $isCamPayCameroonXaf && ($providerBps + $platformBps) >= 10_000)
            || $fixedChargeMinor < 0) {
            throw new RuntimeException('The configured payout fees are invalid.');
        }

        $requestedMinor = null;
        if ($mode === 'BTC') {
            try {
                $amountSats = IntegerMoney::btcToSats($amount);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['amount' => 'Enter a valid BTC amount with up to 8 decimal places.']);
            }
        } else {
            $precisionPattern = $exponent === 0
                ? '/^\\d{1,18}$/'
                : '/^\\d{1,18}(?:\\.\\d{1,'.$exponent.'})?$/';
            if (! preg_match($precisionPattern, trim($amount))) {
                throw ValidationException::withMessages(['amount' => "Enter a {$currency} amount with no more than {$exponent} decimal places."]);
            }
            try {
                $requestedMinor = IntegerMoney::decimalToScaled($amount, $exponent);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['amount' => "Enter a valid {$currency} amount."]);
            }
            if ($requestedMinor <= 0) {
                throw ValidationException::withMessages(['amount' => "Enter a {$currency} amount greater than zero."]);
            }
            if ($requestedMinor > intdiv(PHP_INT_MAX, 10_000)) {
                throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
            }
            if ($requestedMinor > PHP_INT_MAX - $fixedChargeMinor) {
                throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
            }
            if ($isCamPayCameroonXaf) {
                $providerFeeTarget = self::basisPointFee($requestedMinor, $providerBps);
                if ($requestedMinor > PHP_INT_MAX - $providerFeeTarget
                    || $requestedMinor + $providerFeeTarget > PHP_INT_MAX - $fixedChargeMinor) {
                    throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
                }
                $netTargetWithFees = $requestedMinor + $providerFeeTarget + $fixedChargeMinor;
                if ($netTargetWithFees > intdiv(PHP_INT_MAX, 10_000)) {
                    throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
                }
                $grossTarget = self::ceilDiv($netTargetWithFees * 10_000, 10_000 - $platformBps);
            } else {
                $totalBps = $providerBps + $platformBps;
                if ($totalBps >= 10_000) {
                    throw new RuntimeException('The configured payout fees are invalid.');
                }
                $netTargetWithFixedFee = $requestedMinor + $fixedChargeMinor;
                if ($netTargetWithFixedFee > intdiv(PHP_INT_MAX, 10_000)) {
                    throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
                }
                $grossTarget = self::ceilDiv($netTargetWithFixedFee * 10_000, 10_000 - $totalBps);
            }
            if ($grossTarget > intdiv(PHP_INT_MAX, 100_000_000)) {
                throw ValidationException::withMessages(['amount' => 'The requested amount is too large.']);
            }
            $amountSats = self::ceilDiv($grossTarget * 100_000_000, $minorPerBtc);
        }

        $maxSats = max(1, (int) ($market['rail']['maximum_amount_sats'] ?? config('services.fiat_payouts.max_amount_sats', config('services.btc_mobile_money.max_amount_sats', 100_000_000))));
        if ($amountSats <= 0 || $amountSats > $maxSats
            || $amountSats > intdiv(PHP_INT_MAX - 50_000_000, $minorPerBtc)) {
            throw ValidationException::withMessages(['amount' => 'The amount is outside the permitted transfer limit.']);
        }

        $grossMinor = intdiv(($amountSats * $minorPerBtc) + 50_000_000, 100_000_000);
        $percentagePlatformFee = self::basisPointFee($grossMinor, $platformBps);
        if ($percentagePlatformFee > PHP_INT_MAX - $fixedChargeMinor) {
            throw new RuntimeException('The configured payout fee exceeds supported calculation limits.');
        }
        $platformFee = $percentagePlatformFee + $fixedChargeMinor;
        if ($platformFee > $grossMinor) {
            throw new RuntimeException('The configured payout fees exceed the payout amount.');
        }
        if ($isCamPayCameroonXaf) {
            [$recipientMinor, $providerFee] = self::recipientAfterProviderFee(
                $grossMinor - $platformFee,
                $providerBps,
            );
        } else {
            $providerFee = self::basisPointFee($grossMinor, $providerBps);
            if ($providerFee > ($grossMinor - $platformFee)) {
                throw new RuntimeException('The configured payout fees exceed the payout amount.');
            }
            $recipientMinor = $grossMinor - $platformFee - $providerFee;
        }

        $roundingGuard = 0;
        while ($requestedMinor !== null && $recipientMinor < $requestedMinor && $roundingGuard < 100) {
            $amountSats++;
            if ($amountSats > $maxSats || $amountSats > intdiv(PHP_INT_MAX - 50_000_000, $minorPerBtc)) {
                throw ValidationException::withMessages(['amount' => 'The requested amount exceeds the permitted transfer limit.']);
            }
            $grossMinor = intdiv(($amountSats * $minorPerBtc) + 50_000_000, 100_000_000);
            $percentagePlatformFee = self::basisPointFee($grossMinor, $platformBps);
            if ($percentagePlatformFee > PHP_INT_MAX - $fixedChargeMinor) {
                throw new RuntimeException('The configured payout fee exceeds supported calculation limits.');
            }
            $platformFee = $percentagePlatformFee + $fixedChargeMinor;
            if ($platformFee > $grossMinor) {
                throw new RuntimeException('The configured payout fees exceed the payout amount.');
            }
            if ($isCamPayCameroonXaf) {
                [$recipientMinor, $providerFee] = self::recipientAfterProviderFee(
                    $grossMinor - $platformFee,
                    $providerBps,
                );
            } else {
                $providerFee = self::basisPointFee($grossMinor, $providerBps);
                if ($providerFee > ($grossMinor - $platformFee)) {
                    throw new RuntimeException('The configured payout fees exceed the payout amount.');
                }
                $recipientMinor = $grossMinor - $platformFee - $providerFee;
            }
            $roundingGuard++;
        }

        if ($recipientMinor < max(1, (int) ($market['rail']['minimum_payout_minor'] ?? 1))) {
            throw ValidationException::withMessages(['amount' => "The payout is below the minimum allowed {$currency} amount."]);
        }
        if ($requestedMinor !== null && $recipientMinor < $requestedMinor) {
            throw new RuntimeException('Unable to safely round the requested fiat amount to satoshis.');
        }

        $network = $walletSource === 'lightning'
            ? (string) config('bitcoin.lightning.network')
            : (string) config('bitcoin.network');
        if ($network === '') {
            throw ValidationException::withMessages(['wallet_source' => 'The selected Bitcoin wallet network is not configured.']);
        }
        $wallet = Wallet::query()->where('user_id', $user->getKey())->where('asset', 'BTC')
            ->where('network', $network)->where('status', 'active')->first();
        if (! $wallet) {
            throw ValidationException::withMessages(['amount' => 'Your active Bitcoin wallet is not available.']);
        }

        $reference = 'AFP-'.Str::upper(Str::random(18));
        $idempotencyKey ??= (string) Str::uuid();
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'The idempotency key must be a UUID.']);
        }
        $expiresAt = now()->addSeconds($this->quoteTtlSeconds());
        $quoteSnapshot = [
            'pricing_model' => 'btc_usd_x_currency_integer_v1',
            'btc_usd_cents' => $btcUsdCents,
            'usd_currency_milli' => $usdCurrencyMilli,
            'currency_code' => $currency,
            'currency_minor_unit_exponent' => $exponent,
            'market_minor_per_btc' => $marketMinorPerBtc,
            'rate_markup_minor_per_btc' => $markup,
            'minor_per_btc' => $minorPerBtc,
            'btc_price_source' => 'CoinGecko BTC/USD',
            'fx_rate_source' => $fx['source'],
            'market_rate_id' => $adminRate['rate_id'] ?? null,
            'transaction_charge_bps' => $adminRate['transaction_charge_bps'] ?? ($providerBps + $platformBps),
            'transaction_charge_fixed_minor' => $fixedChargeMinor,
            'btc_usd_retrieved_at' => $btc['retrieved_at'] ?? now()->toIso8601String(),
            'fx_retrieved_at' => $fx['retrieved_at'] ?? now()->toIso8601String(),
            'input_mode' => $mode,
            'requested_amount_minor' => $requestedMinor,
            'provider_fee_bps' => $providerBps,
            'provider_fee_basis' => $isCamPayCameroonXaf ? 'recipient_amount_minor' : 'gross_amount_minor',
            'provider_fee_policy' => $isCamPayCameroonXaf ? 'campay_cameroon_xaf_recipient_add_on_v1' : 'configured_provider_fee',
            'platform_fee_bps' => $platformBps,
            'platform_fee_fixed_minor' => $fixedChargeMinor,
        ];

        $quoteRequest = new \App\Middleware\Payments\ValueObjects\PayoutQuoteRequest(
            $market['country_code'],
            $currency,
            $market['payout_rail'],
            $operator,
            $recipientReference,
            $mode === 'BTC' ? $amountSats : (int) $requestedMinor,
            $mode === 'BTC' ? 'BTC' : $currency,
            $network,
            $reference,
            $recipientDetails,
        );

        $normalizedQuote = $provider instanceof \App\Middleware\Contracts\Providers\PayoutQuoteProvider
            ? $provider->quote($quoteRequest)
            : new \App\Middleware\Payments\ValueObjects\PayoutQuote(
                $currency, $grossMinor, $recipientMinor, $providerFee, $platformFee,
                null, $expiresAt->toDateTimeImmutable(), $quoteSnapshot
            );

        if (strtoupper($normalizedQuote->currencyCode) !== $currency
            || $normalizedQuote->recipientAmountMinor < 1
            || $normalizedQuote->grossAmountMinor !== $grossMinor
            || ($requestedMinor !== null && $normalizedQuote->recipientAmountMinor < $requestedMinor)
            || $normalizedQuote->grossAmountMinor !== ($normalizedQuote->recipientAmountMinor
                + $normalizedQuote->providerFeeMinor + $normalizedQuote->platformFeeMinor)) {
            throw new RuntimeException("The selected provider returned an invalid {$currency} payout quote.");
        }
        if ($normalizedQuote->expiresAt !== null) {
            $providerExpiry = Carbon::parse($normalizedQuote->expiresAt);
            if ($providerExpiry->isPast()) {
                throw new RuntimeException('The selected provider returned an expired payout quote.');
            }
            if ($providerExpiry->lt($expiresAt)) {
                $expiresAt = $providerExpiry;
            }
        }

        return DB::transaction(function () use (
            $user, $wallet, $market, $operator, $recipientReference, $recipientDetails,
            $walletSource, $amountSats, $quoteSnapshot, $normalizedQuote, $quoteRequest,
            $provider, $reference, $idempotencyKey, $network, $expiresAt, $sourceMetadata,
            $btc, $fx
        ): PayoutTransaction {
            $existing = PayoutTransaction::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                if ((string) $existing->user_id !== (string) $user->getKey()
                    || (($existing->metadata['user_api']['request_hash'] ?? null) !== ($sourceMetadata['user_api']['request_hash'] ?? null))) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key cannot be reused.']);
                }
                return $existing;
            }

            return PayoutTransaction::query()->create([
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->id,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'network' => $network,
                'country_code' => $market['country_code'],
                'currency_code' => $market['currency_code'],
                'payout_rail' => $market['payout_rail'],
                'operator' => $operator,
                'recipient_reference' => $recipientReference,
                'recipient_details' => $recipientDetails,
                'wallet_source' => $walletSource,
                'funding_source' => 'internal',
                'funding_status' => 'not_required',
                'amount_sats' => $amountSats,
                'gross_amount_minor' => $normalizedQuote->grossAmountMinor,
                'recipient_amount_minor' => $normalizedQuote->recipientAmountMinor,
                'provider_fee_minor' => $normalizedQuote->providerFeeMinor,
                'platform_fee_minor' => $normalizedQuote->platformFeeMinor,
                'quote_snapshot' => array_merge($quoteSnapshot, [
                    'quote_request' => [
                        'country_code' => $quoteRequest->countryCode,
                        'currency_code' => $quoteRequest->currencyCode,
                        'payout_rail' => $quoteRequest->payoutRail,
                        'operator' => $quoteRequest->operator,
                        'amount' => $quoteRequest->amount,
                        'amount_currency' => $quoteRequest->amountCurrency,
                        'network' => $quoteRequest->network,
                    ],
                    'quote_provider' => $provider->identifier(),
                    'provider_quote_reference' => $normalizedQuote->providerQuoteReference,
                    'provider_quote_metadata' => $normalizedQuote->metadata,
                    'btc_price_source' => $btc['source'] ?? 'CoinGecko BTC/USD',
                    'fx_rate_source' => $fx['source'],
                ]),
                'rate_retrieved_at' => Carbon::parse($btc['retrieved_at'] ?? now()),
                'quote_expires_at' => $expiresAt,
                'status' => PayoutTransaction::STATUS_PENDING_2FA,
                'challenge_expires_at' => $expiresAt,
                'challenge_attempts' => 0,
                'metadata' => array_merge($sourceMetadata, [
                    'quote_contract' => 'provider_neutral_v1',
                    'market_name' => $market['country_name'],
                    'currency_name' => $market['currency_name'],
                    'currency_minor_unit_exponent' => $market['minor_unit_exponent'],
                ]),
            ]);
        }, 3);
    }

    /** Return the configured quote TTL, clamped defensively for non-API config sources. */
    private function quoteTtlSeconds(): int
    {
        $configured = config('services.fiat_payouts.quote_ttl_seconds')
            ?? config('services.btc_mobile_money.quote_ttl_seconds', 300);

        return max(30, min(1800, (int) $configured));
    }

    private function calculate(string $amountMode, string $amount, bool $requireLegacySwitch = true): array
    {
        $rateSnapshot = $this->rateSnapshot($requireLegacySwitch);

        $mode = strtoupper($amountMode);
        if (! in_array($mode, ['BTC', 'XAF'], true)) {
            throw ValidationException::withMessages([
                'amount_mode' => 'Choose whether to enter BTC or XAF.',
            ]);
        }

        $btcUsdCents = $rateSnapshot['btc_usd_cents'];
        $usdXafMilli = $rateSnapshot['usd_xaf_milli'];
        // Always use the adjusted rate for both BTC-input and XAF-input calculations.
        $xafPerBtc = $rateSnapshot['xaf_per_btc'];

        $providerBps = max(0, min(5_000, (int) config('services.btc_mobile_money.provider_fee_bps', 100)));
        $platformBps = max(0, min(5_000, (int) config('services.btc_mobile_money.platform_fee_bps', 0)));
        $totalBps = $providerBps + $platformBps;
        if ($totalBps >= 10_000) {
            throw new RuntimeException('The configured payout fees are invalid.');
        }

        $requestedXaf = null;
        if ($mode === 'BTC') {
            $amountSats = IntegerMoney::btcToSats($amount);
        } else {
            if (! preg_match('/^\d{1,12}$/', trim($amount))) {
                throw ValidationException::withMessages([
                    'amount_xaf' => 'Enter a whole-number XAF amount.',
                ]);
            }

            $requestedXaf = (int) $amount;
            if ($requestedXaf <= 0) {
                throw ValidationException::withMessages([
                    'amount_xaf' => 'Enter an XAF amount greater than zero.',
                ]);
            }

            // The entered XAF is the recipient's target net amount. Work backwards
            // from net XAF to gross valuation, then round BTC up to a satoshi.
            $grossTarget = self::ceilDiv($requestedXaf * 10_000, 10_000 - $totalBps);
            if ($grossTarget > intdiv(PHP_INT_MAX, 100_000_000)) {
                throw ValidationException::withMessages([
                    'amount_xaf' => 'The requested XAF amount is too large.',
                ]);
            }

            $amountSats = self::ceilDiv($grossTarget * 100_000_000, $xafPerBtc);
        }

        $maxSats = max(1, (int) config('services.fiat_payouts.max_amount_sats', config('services.btc_mobile_money.max_amount_sats', 100_000_000)));
        if ($amountSats <= 0 || $amountSats > $maxSats) {
            $field = $mode === 'BTC' ? 'amount_btc' : 'amount_xaf';
            throw ValidationException::withMessages([
                $field => 'The amount is outside the permitted transfer limit.',
            ]);
        }

        if ($amountSats > intdiv(PHP_INT_MAX, $xafPerBtc)) {
            throw new RuntimeException('The requested amount exceeds supported quote calculation limits.');
        }

        $grossXaf = intdiv(($amountSats * $xafPerBtc) + 50_000_000, 100_000_000);
        $providerFee = self::ceilDiv($grossXaf * $providerBps, 10_000);
        $platformFee = self::ceilDiv($grossXaf * $platformBps, 10_000);
        $payoutXaf = $grossXaf - $providerFee - $platformFee;

        // Rounding a requested XAF amount up to a satoshi must never produce
        // a recipient payout below the amount the user requested.
        if ($mode === 'XAF') {
            $roundingGuard = 0;
            while ($payoutXaf < $requestedXaf && $roundingGuard < 100) {
                $amountSats++;
                if ($amountSats > $maxSats || $amountSats > intdiv(PHP_INT_MAX, $xafPerBtc)) {
                    throw ValidationException::withMessages([
                        'amount_xaf' => 'The requested XAF amount exceeds the permitted transfer limit.',
                    ]);
                }

                $grossXaf = intdiv(($amountSats * $xafPerBtc) + 50_000_000, 100_000_000);
                $providerFee = self::ceilDiv($grossXaf * $providerBps, 10_000);
                $platformFee = self::ceilDiv($grossXaf * $platformBps, 10_000);
                $payoutXaf = $grossXaf - $providerFee - $platformFee;
                $roundingGuard++;
            }

            if ($payoutXaf < $requestedXaf) {
                throw new RuntimeException('Unable to safely round the requested XAF amount to satoshis.');
            }
        }

        if ($payoutXaf < (int) config('services.btc_mobile_money.min_payout_xaf', 500)) {
            $field = $mode === 'BTC' ? 'amount_btc' : 'amount_xaf';
            throw ValidationException::withMessages([
                $field => 'The XAF payout is below the minimum allowed amount.',
            ]);
        }

        return [
            'input_mode' => $mode,
            'requested_xaf' => $requestedXaf,
            'amount_sats' => $amountSats,
            'btc_usd_cents' => $btcUsdCents,
            'usd_xaf_milli' => $usdXafMilli,
            'market_xaf_per_btc' => $rateSnapshot['market_xaf_per_btc'],
            'rate_markup_xaf_per_btc' => $rateSnapshot['rate_markup_xaf_per_btc'],
            'xaf_per_btc' => $xafPerBtc,
            'gross_xaf' => $grossXaf,
            'provider_fee_xaf' => $providerFee,
            'platform_fee_xaf' => $platformFee,
            'payout_xaf' => $payoutXaf,
            'btc_price_source' => $rateSnapshot['btc_price_source'],
            'fx_rate_source' => $rateSnapshot['fx_rate_source'],
            'btc_usd_retrieved_at' => $rateSnapshot['btc_usd_retrieved_at'],
            'usd_xaf_retrieved_at' => $rateSnapshot['usd_xaf_retrieved_at'],
        ];
    }

    /**
     * Resolve the exact recipient amount when a provider fee is charged on top
     * of the recipient amount. The fixed-point calculation is integer-only and
     * guarantees recipient + provider fee equals the available amount.
     *
     * @return array{0:int,1:int} [recipient amount, provider fee]
     */
    private static function recipientAfterProviderFee(int $availableMinor, int $providerBps): array
    {
        if ($availableMinor < 0 || $providerBps < 0 || $providerBps > 10_000) {
            throw new RuntimeException('Invalid payout provider fee calculation.');
        }

        $recipientMinor = $availableMinor;
        for ($attempt = 0; $attempt < 32; $attempt++) {
            $providerFeeMinor = self::basisPointFee($recipientMinor, $providerBps);
            if ($providerFeeMinor > $availableMinor) {
                throw new RuntimeException('The provider fee exceeds the available payout amount.');
            }
            $nextRecipientMinor = $availableMinor - $providerFeeMinor;
            if ($nextRecipientMinor === $recipientMinor) {
                return [$recipientMinor, $providerFeeMinor];
            }
            $recipientMinor = $nextRecipientMinor;
        }

        throw new RuntimeException('Unable to resolve the provider fee against the recipient amount.');
    }

    private function rateSnapshot(bool $requireLegacySwitch = true): array
    {
        if ($requireLegacySwitch) {
            $this->assertEnabled();
        } elseif (! (bool) config('services.fiat_payouts.enabled', false)) {
            throw new RuntimeException('Fiat payouts are currently disabled.');
        }

        $btc = $this->marketPrice->getBtcUsd();
        if (! is_array($btc) || ! isset($btc['rate']) || ($btc['is_stale'] ?? true)) {
            throw new RuntimeException('A fresh BTC/USD market price is unavailable. Please try again.');
        }

        $fx = $this->fxRates->getRate();
        $btcUsdCents = IntegerMoney::decimalToScaled((string) $btc['rate'], 2);
        $usdXafMilli = IntegerMoney::decimalToScaled((string) $fx['rate'], 3);

        if ($btcUsdCents <= 0 || $usdXafMilli <= 0
            || $btcUsdCents > intdiv(PHP_INT_MAX, $usdXafMilli)) {
            throw new RuntimeException('The current exchange rates exceed supported calculation limits.');
        }

        $marketXafPerBtc = intdiv(($btcUsdCents * $usdXafMilli) + 50_000, 100_000);
        if ($marketXafPerBtc <= 0) {
            throw new RuntimeException('The current exchange rates cannot be used to calculate a quote.');
        }

        // AFRIK earns 20 XAF for each whole BTC converted (pro-rated by BTC amount).
        // The value can be overridden through config/services.php; default is 20.
        $rateMarkupXafPerBtc = max(
            0,
            (int) config('services.btc_mobile_money.rate_markup_xaf_per_btc', 20)
        );

        if ($marketXafPerBtc > PHP_INT_MAX - $rateMarkupXafPerBtc) {
            throw new RuntimeException('The adjusted exchange rate exceeds supported calculation limits.');
        }

        $adjustedXafPerBtc = $marketXafPerBtc + $rateMarkupXafPerBtc;

        return [
            'btc_usd_cents' => $btcUsdCents,
            'usd_xaf_milli' => $usdXafMilli,
            'market_xaf_per_btc' => $marketXafPerBtc,
            'rate_markup_xaf_per_btc' => $rateMarkupXafPerBtc,
            'xaf_per_btc' => $adjustedXafPerBtc,
            'btc_price_source' => 'CoinGecko BTC/USD',
            'fx_rate_source' => (string) ($fx['source'] ?? 'USD/XAF provider'),
            'btc_usd_retrieved_at' => $btc['retrieved_at'] ?? now()->toIso8601String(),
            'usd_xaf_retrieved_at' => $fx['retrieved_at'] ?? now()->toIso8601String(),
        ];
    }

    private function assertEnabled(): void
    {
        if (! config('services.btc_mobile_money.enabled')) {
            throw ValidationException::withMessages([
                'amount' => 'BTC to Mobile Money is not enabled yet.',
            ]);
        }
    }

    /** Calculate ceil(amount * basis points / 10,000) without overflowing. */
    private static function basisPointFee(int $amountMinor, int $basisPoints): int
    {
        if ($amountMinor < 0 || $basisPoints < 0 || $basisPoints > 10_000) {
            throw new RuntimeException('Invalid payout fee configuration.');
        }

        $whole = intdiv($amountMinor, 10_000);
        $remainder = $amountMinor % 10_000;
        $base = $whole * $basisPoints;
        $fraction = self::ceilDiv($remainder * $basisPoints, 10_000);
        if ($base > PHP_INT_MAX - $fraction) {
            throw new RuntimeException('The configured payout fee exceeds supported calculation limits.');
        }

        return $base + $fraction;
    }

    private static function ceilDiv(int $numerator, int $denominator): int
    {
        if ($denominator <= 0 || $numerator < 0) {
            throw new RuntimeException('Invalid quote calculation.');
        }

        return intdiv($numerator, $denominator)
            + (($numerator % $denominator) === 0 ? 0 : 1);
    }
}
