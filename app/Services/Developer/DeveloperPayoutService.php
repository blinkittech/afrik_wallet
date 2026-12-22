<?php

namespace App\Services\Developer;

use App\Models\BitcoinPayout;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ForbiddenHttpException;
// use App\Services\Activity\ActivityLogger;
// use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class DeveloperPayoutService
{
    private const ESTIMATED_VBYTES = 250;

    public function __construct(
        private readonly BitcoinNode $rpc,
        private readonly ActivityLogger $activityLogger
    ) {}

    public function create(
        User $user,
        DeveloperApiKey $apiKey,
        array $attributes,
        string $clientIdempotencyKey,
        Request $request
    ): BitcoinPayout {
        if (! config('bitcoin.payouts.enabled', false)) {
            throw new RuntimeException('Bitcoin payouts are currently disabled.');
        }

        $network = (string) $apiKey->network;

        if (
            ! in_array($network, ['testnet4', 'main'], true)
            || ! (bool) config('bitcoin.networks.' . $network . '.enabled', false)
        ) {
            throw new ForbiddenHttpException(
                'The API key does not match the configured Bitcoin network.'
            );
        }

        if (! $user->hasTwoFactorEnabled()) {
            throw new ForbiddenHttpException(
                'Google Authenticator must be enabled before creating a Bitcoin payout.'
            );
        }

        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();

        if (! $account) {
            throw new ForbiddenHttpException(
                'An active Developer Mode account is required.'
            );
        }

        $amountSats = (int) $attributes['amount_sats'];
        $address = trim((string) $attributes['recipient_address']);

        if ($amountSats < 1) {
            throw ValidationException::withMessages([
                'amount_sats' => 'The payout amount must be at least one satoshi.',
            ]);
        }

        // The database column is globally unique. Namespace the client's
        // key by developer account and network without exposing it.
        $storedIdempotencyKey = hash(
            'sha256',
            $account->id . '|' . ($apiKey->developer_app_id ?? 'legacy') . '|' . $network . '|' . $clientIdempotencyKey
        );

        $requestHash = hash('sha256', json_encode([
            'recipient_address' => $address,
            'amount_sats' => $amountSats,
        ], JSON_THROW_ON_ERROR));

        // Return an existing request before making Bitcoin RPC calls.
        $existing = DB::transaction(function () use (
            $account,
            $network,
            $apiKey,
            $storedIdempotencyKey,
            $requestHash
        ) {
            DeveloperAccount::query()
                ->whereKey($account->id)
                ->lockForUpdate()
                ->firstOrFail();

            $payout = BitcoinPayout::query()
                ->where('idempotency_key', $storedIdempotencyKey)
                ->first();

            if (! $payout) {
                return null;
            }

            if (
                $payout->user_id !== $account->user_id
                || $payout->network !== $network
                || data_get($payout->metadata, 'developer_api.developer_app_id') !== $apiKey->developer_app_id
                || ! hash_equals(
                    (string) data_get(
                        $payout->metadata,
                        'developer_api.request_hash',
                        ''
                    ),
                    $requestHash
                )
            ) {
                throw new ConflictHttpException(
                    'This Idempotency-Key has already been used with different payout details.'
                );
            }

            return $payout;
        }, 3);

        if ($existing) {
            return $existing;
        }

        // Validate the destination against the configured Bitcoin node.
        try {
            $addressResult = $this->rpc->call(
                'validateaddress',
                [$address],
                true
            );
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException(
                'Bitcoin address validation is temporarily unavailable.',
                0,
                $exception
            );
        }

        if (
            ! is_array($addressResult)
            || ($addressResult['isvalid'] ?? false) !== true
        ) {
            throw ValidationException::withMessages([
                'recipient_address' => 'Enter a valid Bitcoin address for the configured network.',
            ]);
        }

        // Obtain a fresh fee estimate from Bitcoin Core.
        try {
            $feeEstimate = $this->rpc->call(
                'estimatesmartfee',
                [6]
            );
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException(
                'Bitcoin network fee estimation is temporarily unavailable.',
                0,
                $exception
            );
        }

        $feeRate = $feeEstimate['feerate'] ?? null;

        if (! is_numeric($feeRate) || (float) $feeRate <= 0) {
            throw new RuntimeException(
                'Bitcoin Core did not return a usable fee estimate.'
            );
        }

        // Bitcoin Core returns BTC per kvB.
        $feeRateBtc = number_format((float) $feeRate, 8, '.', '');

        $feeRateSatsPerKvB = (int) round(
            (float) $feeRateBtc * 100_000_000
        );

        $feeRateSatVbyte = max(
            1,
            (int) ceil($feeRateSatsPerKvB / 1000)
        );

        if (
            $feeRateSatVbyte
            > intdiv(PHP_INT_MAX, self::ESTIMATED_VBYTES)
        ) {
            throw new RuntimeException('The estimated payout fee is too high.');
        }

        $feeSats = $feeRateSatVbyte * self::ESTIMATED_VBYTES;

        $maximumFeeSats = max(
            0,
            (int) config('bitcoin.payouts.max_fee_sats', 50000)
        );

        if ($feeSats > $maximumFeeSats) {
            throw ValidationException::withMessages([
                'amount_sats' => 'The estimated Bitcoin network fee exceeds the maximum permitted payout fee.',
            ]);
        }

        if ($amountSats > PHP_INT_MAX - $feeSats) {
            throw ValidationException::withMessages([
                'amount_sats' => 'The requested payout amount is too large.',
            ]);
        }

        $totalDebitSats = $amountSats + $feeSats;

        $wallet = Wallet::query()
            ->where('user_id', $user->getKey())
            ->where('asset', 'BTC')
            ->where('network', $network)
            ->where('status', 'active')
            ->first();

        if (! $wallet) {
            throw ValidationException::withMessages([
                'amount_sats' => 'Your active Bitcoin wallet is not available.',
            ]);
        }

        return DB::transaction(function () use (
            $user,
            $account,
            $apiKey,
            $wallet,
            $network,
            $address,
            $amountSats,
            $feeSats,
            $totalDebitSats,
            $feeRateSatVbyte,
            $maximumFeeSats,
            $storedIdempotencyKey,
            $requestHash,
            $request
        ) {
            DeveloperAccount::query()
                ->whereKey($account->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Recheck after RPC calls to handle concurrent retries.
            $existing = BitcoinPayout::query()
                ->where('idempotency_key', $storedIdempotencyKey)
                ->first();

            if ($existing) {
                if (
                    $existing->user_id !== $user->getKey()
                    || $existing->network !== $network
                    || ! hash_equals(
                        (string) data_get(
                            $existing->metadata,
                            'developer_api.request_hash',
                            ''
                        ),
                        $requestHash
                    )
                ) {
                    throw new ConflictHttpException(
                        'This Idempotency-Key has already been used with different payout details.'
                    );
                }

                return $existing;
            }

            $payout = BitcoinPayout::query()->create([
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->id,
                'reference' => 'BTC-API-' . Str::upper(Str::random(16)),
                'idempotency_key' => $storedIdempotencyKey,
                'network' => $network,
                'recipient_address' => $address,
                'amount_sats' => $amountSats,
                'fee_sats' => $feeSats,
                'total_debit_sats' => $totalDebitSats,
                'fee_rate_sat_vbyte' => $feeRateSatVbyte,
                'estimated_vbytes' => self::ESTIMATED_VBYTES,
                'status' => BitcoinPayout::STATUS_PENDING_2FA,
                'challenge_expires_at' => now()->addMinutes(5),
                'metadata' => [
                    'fee_estimate_source' => 'bitcoin_core_estimatesmartfee',
                    'fee_estimate_target_blocks' => 6,
                    'fee_estimate_only' => true,
                    'maximum_fee_sats' => $maximumFeeSats,
                    'developer_api' => [
                        'developer_account_id' => $account->id,
                        'api_key_id' => $apiKey->id,
                        'developer_app_id' => $apiKey->developer_app_id,
                        'request_hash' => $requestHash,
                        // 'client_reference' => $request->input('reference'),
                    ],
                ],
            ]);

            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->reserve($user, 'btc_layer1_send', $payout->reference, $totalDebitSats, 'SAT');
            $risk = app(\App\Middleware\Compliance\Risk\PayoutRiskAssessmentService::class)
                ->assessBitcoinOutgoing($user, $payout, 'btc_layer1_send');
            if (($risk['status'] ?? null) === 'pending_review') {
                $payout->forceFill(['status' => BitcoinPayout::STATUS_COMPLIANCE_REVIEW])->save();
            }

            $this->activityLogger->log(
                'bitcoin.payout_created',
                $user,
                'A Bitcoin payout was created through the Developer API.',
                [
                    'payout_reference' => $payout->reference,
                    'network' => $network,
                    'amount_sats' => $amountSats,
                    'estimated_fee_sats' => $feeSats,
                    'developer_account_id' => $account->id,
                    'api_key_id' => $apiKey->id,
                ],
                $request
            );

            return $payout;
        }, 3);
    }



public function authorize(
    Request $request,
    BitcoinPayout $payout,
    BitcoinPayoutReservationService $reservationService,
    ActivityLogger $activityLogger
): JsonResponse {
    /** @var DeveloperApiKey $apiKey */
    $apiKey = $request->attributes->get('developer_api_key');

    $payout = BitcoinPayout::query()
        ->whereKey($payout->id)
        ->where('user_id', $request->user()->getKey())
        ->where('network', $apiKey->network)
        ->first();

    if (! $payout) {
        return $this->notFound();
    }

    if (! config('bitcoin.payouts.enabled', false)) {
        return $this->error(
            'payouts_disabled',
            'Bitcoin payouts are currently disabled.',
            503
        );
    }

    $validated = $request->validate([
        'code' => [
            'required',
            'string',
            'regex:/^\d{6}$/',
        ],
    ]);

    $rateLimitKey = implode(':', [
        'developer-payout-2fa',
        $apiKey->id,
        $payout->id,
    ]);

    if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
        return $this->error(
            'authorization_rate_limited',
            'Too many authorization attempts. Please wait before trying again.',
            429
        );
    }

    try {
        $authorized = $reservationService->authorize(
            $request->user(),
            $payout->id,
            $validated['code'],
            $request
        );

        RateLimiter::clear($rateLimitKey);

        return response()->json([
            'success' => true,
            'message' => 'Payout authorized. It will be processed by AFRIK payout processing.',
            'data' => $this->formatPayout($authorized),
        ]);
    } catch (ValidationException $exception) {
        RateLimiter::hit($rateLimitKey, 300);

        // The reservation transaction rolls back on an invalid code.
        // Persist the failed attempt separately, just as the website flow does.
        DB::transaction(function () use ($request, $payout) {
            $current = BitcoinPayout::query()
                ->where('user_id', $request->user()->getKey())
                ->whereKey($payout->id)
                ->lockForUpdate()
                ->first();

            if (! $current || $current->status !== BitcoinPayout::STATUS_PENDING_2FA) {
                return;
            }

            if (
                ! $current->challenge_expires_at
                || $current->challenge_expires_at->isPast()
            ) {
                $current->update([
                    'status' => BitcoinPayout::STATUS_EXPIRED,
                ]);

                return;
            }

            if ($current->challenge_attempts < 5) {
                $current->increment('challenge_attempts');
            }
        });

        $activityLogger->log(
            'bitcoin.payout_authorization_failed',
            $request->user(),
            'A Developer API Bitcoin payout authorization attempt was rejected.',
            [
                'payout_reference' => $payout->reference,
                'api_key_id' => $apiKey->id,
            ],
            $request
        );

        return $this->error(
            'payout_authorization_rejected',
            'The authenticator code was invalid, expired, or the payout is no longer awaiting authorization.',
            422
        );
    }
    catch (ValidationException $exception) {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'validation_failed',
                'message' => 'The payout details could not be validated.',
                'details' => $exception->errors(),
            ],
        ], 422);
    }

    catch (Throwable $exception) {
            report($exception);

            return $this->error(
                'payout_authorization_failed',
                'The payout could not be authorized.',
                500
            );
        }
    }

}
