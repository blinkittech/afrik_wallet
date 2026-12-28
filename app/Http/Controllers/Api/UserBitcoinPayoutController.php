<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BitcoinPayout;
use App\Models\Wallet;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinPayoutReservationService;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserBitcoinPayoutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $payouts = BitcoinPayout::query()
            ->where('user_id', $request->user()->getKey())
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => $payouts->through(fn (BitcoinPayout $payout) => $this->present($payout)),
        ]);
    }

    public function show(Request $request, int $payout): JsonResponse
    {
        $record = BitcoinPayout::query()
            ->where('user_id', $request->user()->getKey())
            ->whereKey($payout)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    /**
     * Return the same fee estimate used by payout preparation, plus a safe
     * maximum amount that leaves the estimated network fee available.
     */
    public function feeEstimate(
        Request $request,
        BitcoinNode $bitcoin,
        BitcoinBalanceService $balances
    ): JsonResponse {
        if (! (bool) config('bitcoin.payouts.enabled', false)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'bitcoin_payouts_disabled', 'message' => 'Bitcoin withdrawals are currently unavailable.'],
            ], 503);
        }

        try {
            $feeData = $this->estimateFee($bitcoin);
        } catch (Throwable $exception) {
            Log::warning('Bitcoin payout fee preview failed.', [
                'user_id' => $request->user()->getKey(),
                'exception' => $exception::class,
                'reason' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return response()->json([
                'success' => false,
                'error' => ['code' => 'fee_estimate_unavailable', 'message' => 'Bitcoin network fee estimation is temporarily unavailable.'],
            ], 503);
        }

        $maximumFeeSats = max(0, (int) config('bitcoin.payouts.max_fee_sats', 50000));
        if ($feeData['estimated_fee_sats'] > $maximumFeeSats) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'fee_estimate_exceeds_maximum', 'message' => 'The current estimated network fee exceeds the configured maximum.'],
            ], 503);
        }

        $network = (string) config('bitcoin.network', 'main');
        $summary = $balances->getSummary($request->user(), $network);
        $availableSats = max(0, (int) ($summary['available_balance_sats'] ?? 0));
        $maxSendSats = max(0, $availableSats - $feeData['estimated_fee_sats']);

        return response()->json([
            'success' => true,
            'data' => [
                'network' => $network,
                'target_blocks' => $feeData['target_blocks'],
                'fee_rate_sat_vbyte' => $feeData['fee_rate_sat_vbyte'],
                'estimated_vbytes' => $feeData['estimated_vbytes'],
                'estimated_fee_sats' => $feeData['estimated_fee_sats'],
                'max_fee_sats' => $maximumFeeSats,
                'available_balance_sats' => $availableSats,
                'max_send_amount_sats' => $maxSendSats,
                'max_send_amount_btc' => BitcoinBalanceService::formatBtc($maxSendSats),
                'estimated_total_debit_sats' => $maxSendSats + $feeData['estimated_fee_sats'],
                'fee_estimate_source' => 'bitcoin_core_estimatesmartfee',
            ],
        ]);
    }

    private function estimateFee(BitcoinNode $bitcoin): array
    {
        // Bitcoin Core may not have enough recent mempool data for a six-block
        // estimate. Retry progressively shorter targets, accepting only an
        // actual positive feerate returned by the node. Never invent a fee.
        $targets = [6, 3, 2, 1];
        $feeRate = null;
        $selectedTarget = null;
        $lastFailure = null;

        foreach ($targets as $target) {
            try {
                $feeEstimate = $bitcoin->call('estimatesmartfee', [$target]);
                $candidate = is_array($feeEstimate) ? ($feeEstimate['feerate'] ?? null) : null;

                if (is_numeric($candidate) && is_finite((float) $candidate) && (float) $candidate > 0) {
                    $feeRate = (float) $candidate;
                    $selectedTarget = $target;
                    break;
                }

                $errors = is_array($feeEstimate) && is_array($feeEstimate['errors'] ?? null)
                    ? implode('; ', array_map('strval', $feeEstimate['errors']))
                    : 'Bitcoin Core returned no positive feerate.';
                $lastFailure = $errors;
            } catch (\Throwable $exception) {
                // A transport, authentication, or RPC execution failure will
                // not be fixed by changing the confirmation target. Stop here
                // rather than multiplying node timeouts.
                $lastFailure = $exception->getMessage();
                break;
            }
        }

        if ($feeRate === null || $selectedTarget === null) {
            throw new \RuntimeException(
                'Bitcoin Core did not provide a usable fee estimate for targets 6, 3, 2, or 1. '
                . ($lastFailure ? 'Last node response: ' . $lastFailure : '')
            );
        }

        // estimatesmartfee returns BTC per 1,000 virtual bytes (BTC/kvB).
        $satPerVbyte = round(($feeRate * 100_000_000) / 1000, 8);
        $feeRateSatVbyte = max(1, (int) ceil($satPerVbyte));
        $estimatedVbytes = 250;

        if ($feeRateSatVbyte > intdiv(PHP_INT_MAX, $estimatedVbytes)) {
            throw new \RuntimeException('The estimated network fee is too high.');
        }

        return [
            'target_blocks' => $selectedTarget,
            'fee_rate_sat_vbyte' => $feeRateSatVbyte,
            'estimated_vbytes' => $estimatedVbytes,
            'estimated_fee_sats' => $feeRateSatVbyte * $estimatedVbytes,
        ];
    }

    public function store(
        Request $request,
        BitcoinNode $bitcoin,
        ActivityLogger $activity
    ): JsonResponse {
        if (! (bool) config('bitcoin.payouts.enabled', false)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'bitcoin_payouts_disabled', 'message' => 'Bitcoin withdrawals are currently unavailable.'],
            ], 503);
        }

        $data = $request->validate([
            'recipient_address' => ['required', 'string', 'min:14', 'max:120'],
            'amount_btc' => ['required', 'string', 'regex:/^\d{1,8}(\.\d{1,8})?$/'],
        ]);

        $user = $request->user();
        $network = (string) config('bitcoin.network', 'main');
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if (
            strlen($idempotencyKey) < 8
            || strlen($idempotencyKey) > 100
            || ! preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)
        ) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Provide an Idempotency-Key header containing 8 to 100 letters, numbers, dots, underscores, colons or hyphens.',
            ]);
        }
        $amountSats = $this->btcToSatoshis($data['amount_btc']);
        if ($amountSats <= 0) {
            throw ValidationException::withMessages(['amount_btc' => 'Enter an amount greater than zero.']);
        }

        $existing = BitcoinPayout::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            if ((string) $existing->user_id !== (string) $user->getKey()) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key has already been used.']], 409);
            }
            if ($existing->recipient_address !== trim($data['recipient_address']) || (int) $existing->amount_sats !== $amountSats) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_payload_mismatch', 'message' => 'This idempotency key was already used with a different payout request.']], 409);
            }
            return response()->json(['success' => true, 'data' => $this->present($existing)], 200);
        }

        $wallet = Wallet::query()
            ->where('user_id', $user->getKey())
            ->where('asset', 'BTC')
            ->where('network', $network)
            ->where('status', 'active')
            ->first();

        if (! $wallet) {
            throw ValidationException::withMessages(['amount_btc' => 'Your Bitcoin wallet is not available on the configured network.']);
        }

        $address = trim($data['recipient_address']);
        try {
            $addressResult = $bitcoin->call('validateaddress', [$address], true);
        } catch (Throwable $exception) {
            Log::warning('Bitcoin payout address validation failed.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'bitcoin_node_unavailable', 'message' => 'Bitcoin address validation is temporarily unavailable.']], 503);
        }

        if (! is_array($addressResult) || ! ($addressResult['isvalid'] ?? false)) {
            throw ValidationException::withMessages(['recipient_address' => 'Enter a valid Bitcoin address for the configured network.']);
        }

        try {
            $feeData = $this->estimateFee($bitcoin);
        } catch (Throwable $exception) {
            Log::warning('Bitcoin payout fee estimation failed.', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
                'reason' => mb_substr($exception->getMessage(), 0, 500),
            ]);
            return response()->json(['success' => false, 'error' => ['code' => 'fee_estimate_unavailable', 'message' => 'Bitcoin network fee estimation is temporarily unavailable.']], 503);
        }

        $feeRateSatVbyte = $feeData['fee_rate_sat_vbyte'];
        $estimatedVbytes = $feeData['estimated_vbytes'];
        $feeSats = $feeData['estimated_fee_sats'];
        $maximumFeeSats = max(0, (int) config('bitcoin.payouts.max_fee_sats', 50000));
        if ($feeSats > $maximumFeeSats) {
            throw ValidationException::withMessages(['amount_btc' => 'The estimated network fee exceeds the configured maximum.']);
        }
        if ($amountSats > PHP_INT_MAX - $feeSats) {
            throw ValidationException::withMessages(['amount_btc' => 'The requested amount is too large.']);
        }

        try {
            $payout = DB::transaction(function () use ($user, $wallet, $idempotencyKey, $network, $address, $amountSats, $feeSats, $feeRateSatVbyte, $estimatedVbytes, $maximumFeeSats, $feeData): BitcoinPayout {
                $payout = BitcoinPayout::query()->create([
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->getKey(),
                'reference' => 'BTC-OUT-'.Str::upper(Str::random(16)),
                'idempotency_key' => $idempotencyKey,
                'network' => $network,
                'recipient_address' => $address,
                'amount_sats' => $amountSats,
                'fee_sats' => $feeSats,
                'total_debit_sats' => $amountSats + $feeSats,
                'fee_rate_sat_vbyte' => $feeRateSatVbyte,
                'estimated_vbytes' => $estimatedVbytes,
                'status' => BitcoinPayout::STATUS_PENDING_2FA,
                'challenge_expires_at' => now()->addMinutes(5),
                'metadata' => [
                    'fee_estimate_source' => 'bitcoin_core_estimatesmartfee',
                    'fee_estimate_target_blocks' => $feeData['target_blocks'],
                    'fee_estimate_only' => true,
                    'maximum_fee_sats' => $maximumFeeSats,
                ],
                ]);
                app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                    ->reserve($user, 'btc_layer1_send', $payout->reference, $amountSats + $feeSats, 'SAT');
                $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
                    ->assessBitcoinOutgoing($user, $payout, 'btc_layer1_send');
                if (($risk['status'] ?? null) === 'pending_review') {
                    $payout->forceFill(['status' => BitcoinPayout::STATUS_COMPLIANCE_REVIEW])->save();
                }
                return $payout->fresh();
            }, 3);
        } catch (QueryException $exception) {
            $duplicate = BitcoinPayout::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($duplicate && (string) $duplicate->user_id !== (string) $user->getKey()) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key has already been used.']], 409);
            }
            if ($duplicate) {
                if ($duplicate->recipient_address !== trim($data['recipient_address']) || (int) $duplicate->amount_sats !== $amountSats) {
                    return response()->json(['success' => false, 'error' => ['code' => 'idempotency_payload_mismatch', 'message' => 'This idempotency key was already used with a different payout request.']], 409);
                }
                return response()->json(['success' => true, 'data' => $this->present($duplicate)], 200);
            }
            throw $exception;
        }

        $activity->log('bitcoin.payout_created', $user, 'A Bitcoin payout authorization request was created.', [
            'payout_reference' => $payout->reference,
            'network' => $network,
            'amount_sats' => $amountSats,
            'estimated_fee_sats' => $feeSats,
        ], $request);

        return response()->json([
            'success' => true,
            'message' => 'Payout prepared. Authorize it with your authenticator before execution.',
            'data' => $this->present($payout),
        ], 201);
    }

    public function authorize(
        Request $request,
        int $payout,
        BitcoinPayoutReservationService $reservation,
        ActivityLogger $activity
    ): JsonResponse {
        $user = $request->user();
        $record = BitcoinPayout::query()
            ->where('user_id', $user->getKey())
            ->whereKey($payout)
            ->firstOrFail();

        if (! (bool) config('bitcoin.payouts.enabled', false)) {
            return response()->json(['success' => false, 'error' => ['code' => 'bitcoin_payouts_disabled', 'message' => 'Bitcoin withdrawals are currently unavailable.']], 503);
        }

        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $rateKey = 'user-bitcoin-payout-2fa:'.$user->getKey().':'.$record->getKey().':'.$request->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'authorization_rate_limited', 'message' => 'Too many authorization attempts. Try again later.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }

        try {
            $authorized = $reservation->authorize($user, (int) $record->getKey(), $data['code'], $request);
            RateLimiter::clear($rateKey);

            return response()->json([
                'success' => true,
                'message' => 'Payout authorized and funds reserved. Execution and confirmation are handled by the payout processor.',
                'data' => $this->present($authorized),
            ], 202);
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['code'] ?? [];
            $totpFailure = collect($messages)->contains(fn (string $message): bool => str_contains(strtolower($message), 'authenticator code') || str_contains(strtolower($message), 'already been used'));

            if ($totpFailure) {
                RateLimiter::hit($rateKey, 300);
                BitcoinPayout::query()->whereKey($record->getKey())
                    ->where('user_id', $user->getKey())
                    ->where('status', BitcoinPayout::STATUS_PENDING_2FA)
                    ->increment('challenge_attempts');
                $activity->log('bitcoin.payout_authorization_failed', $user, 'A Bitcoin payout authorization attempt was rejected.', ['payout_reference' => $record->reference], $request);
            }

            throw $exception;
        }
    }

    public function cancel(Request $request, int $payout, ActivityLogger $activity): JsonResponse
    {
        [$cancelled, $record] = DB::transaction(function () use ($request, $payout, $activity): array {
            // Match the authorization lock order: user first, then payout. This
            // serializes cancellation against TOTP authorization for this user.
            $user = User::query()
                ->whereKey($request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $record = BitcoinPayout::query()
                ->where('user_id', $user->getKey())
                ->whereKey($payout)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($record->status, [BitcoinPayout::STATUS_PENDING_2FA, BitcoinPayout::STATUS_COMPLIANCE_REVIEW], true)) {
                return [false, $record];
            }

            $record->forceFill(['status' => BitcoinPayout::STATUS_CANCELLED])->save();
            \App\Models\PayoutRiskAssessment::query()->where('bitcoin_payout_id', $record->getKey())
                ->where('status', \App\Models\PayoutRiskAssessment::STATUS_PENDING)
                ->update(['status' => \App\Models\PayoutRiskAssessment::STATUS_CANCELLED, 'decision' => 'cancelled', 'review_reason' => 'Customer cancelled before authorization.', 'updated_at' => now()]);
            $activity->log(
                'bitcoin.payout_cancelled',
                $user,
                'A pending Bitcoin payout was cancelled.',
                ['payout_reference' => $record->reference],
                $request
            );

            return [true, $record->fresh()];
        }, 3);

        if ($cancelled) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('btc_layer1_send', $record->reference, 'Customer cancelled before authorization and execution.');
        }

        if (! $cancelled) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payout_not_cancellable',
                    'message' => 'Only a payout awaiting authorization can be cancelled.',
                ],
            ], 409);
        }

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    private function btcToSatoshis(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad($fraction, 8, '0');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;

        if (strlen($whole) > 8) {
            throw ValidationException::withMessages(['amount_btc' => 'The requested amount is too large.']);
        }

        return ((int) $whole * 100_000_000) + (int) $fraction;
    }

    private function present(BitcoinPayout $payout): array
    {
        return [
            'id' => $payout->getKey(),
            'reference' => $payout->reference,
            'network' => $payout->network,
            'recipient_address' => $payout->recipient_address,
            'amount_sats' => (int) $payout->amount_sats,
            'fee_sats' => (int) $payout->fee_sats,
            'total_debit_sats' => (int) $payout->total_debit_sats,
            'status' => $payout->status,
            'txid' => $payout->txid,
            'confirmations' => (int) $payout->confirmations,
            'challenge_expires_at' => $payout->challenge_expires_at?->toIso8601String(),
            'authorized_at' => $payout->authorized_at?->toIso8601String(),
            'broadcast_at' => $payout->broadcast_at?->toIso8601String(),
            'confirmed_at' => $payout->confirmed_at?->toIso8601String(),
            'failure_reason' => $payout->failure_reason,
            'created_at' => $payout->created_at?->toIso8601String(),
        ];
    }
}
