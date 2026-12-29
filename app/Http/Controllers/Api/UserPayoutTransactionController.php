<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PayoutTransaction;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Payments\Payouts\CanonicalPayoutAuthorizationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Canonical provider-neutral payout API. Only configured corridors are accepted. */
final class UserPayoutTransactionController extends Controller
{
    public function quote(Request $request, BtcLocalFiatQuoteService $quotes, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'payout_rail' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'operator' => ['sometimes', 'nullable', 'string', 'max:64'],
            'recipient_reference' => ['nullable', 'string', 'max:256'],
            'recipient_details' => ['nullable', 'array'],
            'recipient_details.*' => ['nullable', 'string', 'max:256'],
            'amount_mode' => ['required', 'string', 'max:3'],
            'amount' => ['required', 'string', 'max:30'],
            'wallet_source' => ['nullable', 'string', 'in:onchain,lightning'],
        ]);
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['idempotency_key' => 'A valid UUID Idempotency-Key header is required.']);
        }
        $payload = [
            'country_code' => strtoupper($data['country_code']),
            'currency_code' => strtoupper($data['currency_code']),
            'payout_rail' => strtolower($data['payout_rail']),
            'operator' => strtoupper((string) ($data['operator'] ?? '')),
            'recipient_reference' => isset($data['recipient_reference'])
                ? trim($data['recipient_reference']) : null,
            'recipient_details' => $data['recipient_details'] ?? [],
            'amount_mode' => strtoupper($data['amount_mode']),
            'amount' => trim($data['amount']),
            'wallet_source' => $data['wallet_source'] ?? 'onchain',
        ];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $existing = PayoutTransaction::query()->where('idempotency_key', $key)->first();
        if ($existing) {
            if ((string) $existing->user_id !== (string) $request->user()->getKey()) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key has already been used.']], 409);
            }
            if (($existing->metadata['user_api']['request_hash'] ?? null) !== $hash) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_payload_mismatch', 'message' => 'This idempotency key was already used with a different quote request.']], 409);
            }
            return response()->json(['success' => true, 'data' => $this->present($existing)], 200);
        }

        try {
            $payout = $quotes->createCanonicalForCorridor(
                $request->user(),
                $payload['country_code'],
                $payload['currency_code'],
                $payload['payout_rail'],
                $payload['operator'],
                $payload['recipient_reference'],
                $payload['recipient_details'],
                $payload['amount_mode'],
                $payload['amount'],
                $payload['wallet_source'],
                ['source' => 'canonical_user_api', 'user_api' => ['request_hash' => $hash]],
                $key
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            $duplicate = PayoutTransaction::query()->where('idempotency_key', $key)->first();
            if ($duplicate && (string) $duplicate->user_id === (string) $request->user()->getKey()
                && ($duplicate->metadata['user_api']['request_hash'] ?? null) === $hash) {
                return response()->json(['success' => true, 'data' => $this->present($duplicate)], 200);
            }
            if ($duplicate) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key cannot be reused.']], 409);
            }
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'error' => ['code' => 'quote_unavailable', 'message' => 'A payout quote is temporarily unavailable.']], 503);
        }

        $activity->log('bitcoin.fiat_payout.quote_created', $request->user(),
            'A canonical provider-neutral local-fiat payout quote was created.', [
                'payout_transaction_id' => $payout->id,
                'reference' => $payout->reference,
                'country_code' => $payout->country_code,
                'currency_code' => $payout->currency_code,
                'payout_rail' => $payout->payout_rail,
                'operator' => $payout->operator,
                'recipient_suffix' => substr((string) $payout->recipient_reference, -4),
                'amount_sats' => (int) $payout->amount_sats,
                'recipient_amount_minor' => (int) $payout->recipient_amount_minor,
                'idempotency_key' => $key,
            ], $request);

        return response()->json(['success' => true, 'message' => 'Quote created. Authorize it with Google Authenticator before provider submission.', 'data' => $this->present($payout)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:quoted,pending_2fa,processing,provider_unknown,settled,failed,expired,awaiting_payment,amount_mismatch,funding_review,compliance_review'],
            'country_code' => ['sometimes', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'payout_rail' => ['sometimes', 'string', 'max:40', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = PayoutTransaction::query()->where('user_id', $request->user()->getKey())
            ->whereNull('legacy_btc_mobile_money_payout_id');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['country_code'])) {
            $query->where('country_code', strtoupper($filters['country_code']));
        }
        if (isset($filters['currency_code'])) {
            $query->where('currency_code', strtoupper($filters['currency_code']));
        }
        if (isset($filters['payout_rail'])) {
            $query->where('payout_rail', strtolower($filters['payout_rail']));
        }

        $items = $query->latest('id')->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'success' => true,
            'data' => $items->through(fn (PayoutTransaction $item) => $this->present($item)),
        ]);
    }

    public function show(Request $request, int $payout): JsonResponse
    {
        $item = PayoutTransaction::query()->where('user_id', $request->user()->getKey())
            ->whereNull('legacy_btc_mobile_money_payout_id')->whereKey($payout)->firstOrFail();
        return response()->json(['success' => true, 'data' => $this->present($item)]);
    }

    public function authorize(Request $request, int $payout, CanonicalPayoutAuthorizationService $authorization): JsonResponse
    {
        $user = $request->user();
        $record = PayoutTransaction::query()->where('user_id', $user->getKey())
            ->whereNull('legacy_btc_mobile_money_payout_id')->whereKey($payout)->firstOrFail();
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $rateKey = 'user-canonical-payout-2fa:' . $user->getKey() . ':' . $record->getKey() . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'authorization_rate_limited', 'message' => 'Too many authorization attempts. Try again later.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }
        try {
            $updated = $authorization->authorize($user, (int) $record->getKey(), $data['code']);
            RateLimiter::clear($rateKey);
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['code'] ?? [];
            if (collect($messages)->contains(fn (string $message) => str_contains(strtolower($message), 'authenticator code') || str_contains(strtolower($message), 'already been used'))) {
                RateLimiter::hit($rateKey, 300);
                PayoutTransaction::query()->whereKey($record->getKey())->where('user_id', $user->getKey())
                    ->where('status', PayoutTransaction::STATUS_PENDING_2FA)->increment('challenge_attempts');
            }
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $fresh = $record->fresh();
            return response()->json(['success' => false, 'error' => ['code' => 'payout_result_unknown', 'message' => 'The payout result is being reconciled. Check its status before submitting another request.'], 'data' => $this->present($fresh)], 202);
        }
        $terminal = in_array($updated->status, [PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED], true);
        return response()->json(['success' => true, 'message' => $this->authorizationMessage($updated), 'data' => $this->present($updated)], $terminal ? 200 : 202);
    }

    private function authorizationMessage(PayoutTransaction $payout): string
    {
        return match ($payout->status) {
            PayoutTransaction::STATUS_SETTLED => 'The payout has settled.',
            PayoutTransaction::STATUS_FAILED => 'The provider confirmed failure and the BTC refund was posted.',
            PayoutTransaction::STATUS_PROVIDER_UNKNOWN => 'The provider result is uncertain. BTC remains reserved and AFRIK will reconcile it. Do not submit another payout.',
            PayoutTransaction::STATUS_COMPLIANCE_REVIEW => 'The payout is pending compliance review.',
            default => 'The payout was authorized and submitted for processing.',
        };
    }

    /** Present the immutable quote fees in terms customers can understand. */
    private function feeBreakdown(PayoutTransaction $payout): array
    {
        $snapshot = is_array($payout->quote_snapshot) ? $payout->quote_snapshot : [];
        $isCamPayCharge = ($snapshot['provider_fee_policy'] ?? null) === 'campay_cameroon_xaf_recipient_add_on_v1';
        $providerFeeBps = max(0, (int) ($snapshot['provider_fee_bps'] ?? 0));
        $providerFeeRatePercent = rtrim(rtrim(number_format($providerFeeBps / 100, 2, '.', ''), '0'), '.');
        $providerFeeRate = $providerFeeRatePercent.'%';

        return [
            'recipient_receives_minor' => (int) $payout->recipient_amount_minor,
            'provider_charge' => [
                'amount_minor' => (int) $payout->provider_fee_minor,
                'rate_bps' => $providerFeeBps,
                'rate_percent' => $providerFeeRate,
                'basis' => $isCamPayCharge ? 'recipient_amount_minor' : (string) ($snapshot['provider_fee_basis'] ?? 'gross_amount_minor'),
                'label' => $isCamPayCharge ? 'CamPay payout charge ('.$providerFeeRate.')' : 'Provider charge',
                'added_on_top' => $isCamPayCharge,
            ],
            'platform_fee_minor' => (int) $payout->platform_fee_minor,
            'gross_paid_minor' => (int) $payout->gross_amount_minor,
        ];
    }

    /**
     * Expose the immutable pricing inputs and USD equivalents captured when
     * the quote was created. Never fetch live rates while presenting an
     * existing quote, because that would change its displayed economics.
     */
    private function pricingSnapshot(PayoutTransaction $payout): ?array
    {
        $snapshot = is_array($payout->quote_snapshot) ? $payout->quote_snapshot : [];
        $btcUsdCents = filter_var($snapshot['btc_usd_cents'] ?? null, FILTER_VALIDATE_INT);
        $currencyRateMilli = filter_var(
            $snapshot['usd_currency_milli'] ?? $snapshot['usd_xaf_milli'] ?? null,
            FILTER_VALIDATE_INT
        );
        $exponent = max(0, min(3, (int) ($snapshot['currency_minor_unit_exponent'] ?? 0)));

        if ($btcUsdCents === false || $btcUsdCents <= 0
            || $currencyRateMilli === false || $currencyRateMilli <= 0) {
            return null;
        }

        $currency = strtoupper((string) ($snapshot['currency_code'] ?? $payout->currency_code));
        $result = [
            'btc_usd_rate' => $this->formatScaledRate($btcUsdCents, 2),
            'btc_price_source' => $snapshot['btc_price_source'] ?? null,
            'usd_currency_rate' => $this->formatScaledRate($currencyRateMilli, 3),
            'currency_rate_source' => $snapshot['fx_rate_source'] ?? null,
            'currency_code' => $currency,
            'currency_minor_unit_exponent' => $exponent,
            'btc_debit_usd_minor' => $this->satsToUsdMinor((int) $payout->amount_sats, $btcUsdCents),
            'gross_usd_minor' => $this->currencyMinorToUsdMinor((int) $payout->gross_amount_minor, $currencyRateMilli, $exponent),
            'recipient_usd_minor' => $this->currencyMinorToUsdMinor((int) $payout->recipient_amount_minor, $currencyRateMilli, $exponent),
            'provider_fee_usd_minor' => $this->currencyMinorToUsdMinor((int) $payout->provider_fee_minor, $currencyRateMilli, $exponent),
            'platform_fee_usd_minor' => $this->currencyMinorToUsdMinor((int) $payout->platform_fee_minor, $currencyRateMilli, $exponent),
        ];

        // Keep the original response keys for existing XAF consumers.
        if ($currency === 'XAF') {
            $result['usd_xaf_rate'] = $result['usd_currency_rate'];
            $result['usd_xaf_rate_source'] = $result['currency_rate_source'];
        }

        return $result;
    }

    private function formatScaledRate(int $value, int $scale): string
    {
        $factor = 10 ** $scale;

        return intdiv($value, $factor).'.'.str_pad((string) ($value % $factor), $scale, '0', STR_PAD_LEFT);
    }

    /** Convert satoshis to USD cents using integer arithmetic and half-up rounding. */
    private function satsToUsdMinor(int $sats, int $btcUsdCents): ?int
    {
        if ($sats < 0 || $btcUsdCents <= 0) {
            return null;
        }

        $wholeBtc = intdiv($sats, 100_000_000);
        $remainingSats = $sats % 100_000_000;

        if ($wholeBtc > intdiv(PHP_INT_MAX, $btcUsdCents)
            || $remainingSats > intdiv(PHP_INT_MAX - 50_000_000, $btcUsdCents)) {
            return null;
        }

        $wholeCents = $wholeBtc * $btcUsdCents;
        $fractionCents = intdiv(($remainingSats * $btcUsdCents) + 50_000_000, 100_000_000);

        if ($wholeCents > PHP_INT_MAX - $fractionCents) {
            return null;
        }

        return $wholeCents + $fractionCents;
    }

    /** Convert fiat minor units to USD cents using the quote's captured FX rate. */
    private function currencyMinorToUsdMinor(int $minor, int $currencyRateMilli, int $exponent): ?int
    {
        $scale = 10 ** max(0, min(3, $exponent));
        $denominator = $currencyRateMilli * $scale;
        if ($minor < 0 || $currencyRateMilli <= 0 || $denominator <= 0
            || $minor > intdiv(PHP_INT_MAX - intdiv($denominator, 2), 100_000)) {
            return null;
        }

        return intdiv(($minor * 100_000) + intdiv($denominator, 2), $denominator);
    }

    private function present(PayoutTransaction $payout): array
    {
        return [
            'id' => $payout->getKey(), 'reference' => $payout->reference,
            'country_code' => $payout->country_code, 'currency_code' => $payout->currency_code,
            'currency_name' => $payout->metadata['currency_name'] ?? $payout->currency_code,
            'currency_minor_unit_exponent' => (int) ($payout->metadata['currency_minor_unit_exponent'] ?? 0),
            'payout_rail' => $payout->payout_rail, 'operator' => $payout->operator,
            'recipient_reference' => $payout->recipient_reference,
            'recipient_details' => $payout->recipient_details,
            'amount_sats' => (int) $payout->amount_sats,
            'gross_amount_minor' => (int) $payout->gross_amount_minor,
            'recipient_amount_minor' => (int) $payout->recipient_amount_minor,
            'provider_fee_minor' => (int) $payout->provider_fee_minor,
            'provider_fee_rate_bps' => (int) (($payout->quote_snapshot['provider_fee_bps'] ?? 0)),
            'provider_fee_basis' => $payout->quote_snapshot['provider_fee_basis'] ?? 'gross_amount_minor',
            'platform_fee_minor' => (int) $payout->platform_fee_minor,
            'fee_breakdown' => $this->feeBreakdown($payout),
            'pricing' => $this->pricingSnapshot($payout),
            'status' => $payout->status, 'provider' => $payout->provider,
            'provider_status' => $payout->provider_status,
            'quote_expires_at' => $payout->quote_expires_at?->toIso8601String(),
            'settled_at' => $payout->settled_at?->toIso8601String(),
            'refunded_at' => $payout->refunded_at?->toIso8601String(),
            'failure_reason' => $payout->failure_reason,
            'created_at' => $payout->created_at?->toIso8601String(),
        ];
    }
}
