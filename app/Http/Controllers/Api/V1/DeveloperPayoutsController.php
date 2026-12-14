<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BitcoinPayout;
use App\Models\DeveloperApiKey;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinPayoutReservationService;
use App\Services\Developer\DeveloperPayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ForbiddenHttpException;
use RuntimeException;
use Throwable;

class DeveloperPayoutsController extends Controller
{
    public function store(
        Request $request,
        DeveloperPayoutService $payoutService
    ): JsonResponse {
        $idempotencyKey = trim(
            (string) $request->header('Idempotency-Key', '')
        );

        if (
            strlen($idempotencyKey) < 8
            || strlen($idempotencyKey) > 120
            || ! preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)
        ) {
            return $this->error(
                'invalid_idempotency_key',
                'Provide an Idempotency-Key header containing 8 to 120 valid characters.',
                400
            );
        }

        $validated = $request->validate([
            'recipient_address' => [
                'required',
                'string',
                'min:14',
                'max:120',
            ],
            'amount_sats' => [
                'required',
                'integer',
                'min:1',
                'max:9223372036854775807',
            ],
        ]);

        /** @var DeveloperApiKey|null $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        if (! $apiKey) {
            return $this->error(
                'invalid_api_key',
                'A valid Developer API key is required.',
                401
            );
        }

        try {
            $payout = $payoutService->create(
                $request->user(),
                $apiKey,
                $validated,
                $idempotencyKey,
                $request
            );

            return response()->json([
                'success' => true,
                'data' => $this->formatPayout($payout),
            ], $payout->wasRecentlyCreated ? 201 : 200);

        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'The payout details could not be validated.',
                    'details' => $exception->errors(),
                ],
            ], 422);

        } catch (ConflictHttpException $exception) {
            return $this->error(
                'idempotency_conflict',
                $exception->getMessage(),
                409
            );

        } catch (ForbiddenHttpException $exception) {
            return $this->error(
                'payout_not_permitted',
                $exception->getMessage(),
                403
            );

        } catch (RuntimeException $exception) {
            report($exception);

            return $this->error(
                'payout_unavailable',
                'The payout could not be created at this time. Retry with the same Idempotency-Key.',
                503
            );

        } catch (Throwable $exception) {
            report($exception);

            return $this->error(
                'payout_creation_failed',
                'The payout could not be created.',
                500
            );
        }
    }

    public function index(Request $request): JsonResponse
    {
        /** @var DeveloperApiKey|null $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        if (! $apiKey) {
            return $this->error(
                'invalid_api_key',
                'A valid Developer API key is required.',
                401
            );
        }

        $validated = $request->validate([
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    BitcoinPayout::STATUS_PENDING_2FA,
                    BitcoinPayout::STATUS_AUTHORIZED,
                    BitcoinPayout::STATUS_QUEUED,
                    BitcoinPayout::STATUS_BROADCAST_UNKNOWN,
                    BitcoinPayout::STATUS_BROADCAST,
                    BitcoinPayout::STATUS_CONFIRMED,
                    BitcoinPayout::STATUS_FAILED,
                    BitcoinPayout::STATUS_EXPIRED,
                    BitcoinPayout::STATUS_CANCELLED,
                ]),
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $query = $this->scopePayoutsToApp(BitcoinPayout::query(), $apiKey)
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $payouts = $query->paginate(
            (int) ($validated['per_page'] ?? 20)
        );

        return response()->json([
            'success' => true,
            'data' => $payouts->getCollection()
                ->map(
                    fn (BitcoinPayout $payout) => $this->formatPayout($payout)
                )
                ->values(),
            'meta' => [
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'per_page' => $payouts->perPage(),
                'total' => $payouts->total(),
            ],
        ]);
    }

    public function show(
        Request $request,
        BitcoinPayout $payout
    ): JsonResponse {
        /** @var DeveloperApiKey|null $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        if (! $apiKey) {
            return $this->error(
                'invalid_api_key',
                'A valid Developer API key is required.',
                401
            );
        }

        $payout = $this->scopePayoutsToApp(BitcoinPayout::query(), $apiKey)
            ->whereKey($payout->id)
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network)
            ->first();

        if (! $payout) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatPayout($payout),
        ]);
    }

    public function authorize(
        Request $request,
        BitcoinPayout $payout,
        BitcoinPayoutReservationService $reservationService,
        ActivityLogger $activityLogger
    ): JsonResponse {
        /** @var DeveloperApiKey|null $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        if (! $apiKey) {
            return $this->error(
                'invalid_api_key',
                'A valid Developer API key is required.',
                401
            );
        }

        if (! config('bitcoin.payouts.enabled')) {
            return $this->error(
                'payouts_disabled',
                'Bitcoin payouts are currently unavailable.',
                503
            );
        }

        $payout = $this->scopePayoutsToApp(BitcoinPayout::query(), $apiKey)
            ->whereKey($payout->id)
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network)
            ->first();

        if (! $payout) {
            return $this->notFound();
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
            $messages = collect($exception->errors())
                ->flatten()
                ->map(fn ($message) => (string) $message);

            /*
             * The reservation service uses the "code" validation key
             * for several different business conditions. Only genuine
             * invalid or previously-used authenticator codes should
             * consume a failed authorization attempt.
             */
            $invalidAuthenticatorCode = $messages->contains(
                fn (string $message) =>
                    str_contains(
                        strtolower($message),
                        'authenticator code is invalid'
                    )
                    || str_contains(
                        strtolower($message),
                        'authenticator code has already been used'
                    )
            );

            $expiredChallenge = $messages->contains(
                fn (string $message) =>
                    str_contains(
                        strtolower($message),
                        'authorization has expired'
                    )
            );

            $attemptLimitReached = $messages->contains(
                fn (string $message) =>
                    str_contains(
                        strtolower($message),
                        'too many attempts'
                    )
            );

            $twoFactorNotEnabled = $messages->contains(
                fn (string $message) =>
                    str_contains(
                        strtolower($message),
                        'enable google authenticator'
                    )
            );

            /*
             * Expired challenges are terminal. Persist the expiration
             * because the reservation service transaction rolls back
             * when it throws its validation exception.
             */
            if ($expiredChallenge) {
                DB::transaction(function () use ($payout) {
                    $lockedPayout = BitcoinPayout::query()
                        ->whereKey($payout->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        $lockedPayout
                        && $lockedPayout->status === BitcoinPayout::STATUS_PENDING_2FA
                    ) {
                        $lockedPayout->status = BitcoinPayout::STATUS_EXPIRED;
                        $lockedPayout->save();
                    }
                });

                try {
                    $activityLogger->log(
                        'bitcoin.payout_authorization_expired',
                        $request->user(),
                        'Developer API Bitcoin payout authorization challenge expired.',
                        [
                            'payout_id' => $payout->id,
                            'payout_reference' => $payout->reference,
                            'api_key_id' => $apiKey->id,
                            'network' => $apiKey->network,
                        ],
                        $request
                    );
                } catch (Throwable $loggingException) {
                    report($loggingException);
                }

                return $this->error(
                    'payout_authorization_rejected',
                    'This payout authorization has expired. Create a new payout request.',
                    422
                );
            }

            if ($attemptLimitReached) {
                return $this->error(
                    'authorization_attempts_exceeded',
                    'Too many authorization attempts. Create a new payout request.',
                    429
                );
            }

            if ($twoFactorNotEnabled) {
                return $this->error(
                    'two_factor_required',
                    'Enable Google Authenticator before authorizing Bitcoin payouts.',
                    403
                );
            }

            /*
             * Count only invalid or replayed authenticator codes.
             * Other validation failures, such as insufficient funds,
             * invalid accounting values, or network mismatches, do not
             * consume the 2FA attempt allowance.
             */
            if ($invalidAuthenticatorCode) {
                RateLimiter::hit($rateLimitKey, 300);

                $attemptResult = DB::transaction(function () use ($payout) {
                    $lockedPayout = BitcoinPayout::query()
                        ->whereKey($payout->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        ! $lockedPayout
                        || $lockedPayout->status !== BitcoinPayout::STATUS_PENDING_2FA
                    ) {
                        return [
                            'counted' => false,
                            'expired' => false,
                            'attempts' => null,
                        ];
                    }

                    if (
                        ! $lockedPayout->challenge_expires_at
                        || $lockedPayout->challenge_expires_at->isPast()
                    ) {
                        $lockedPayout->status = BitcoinPayout::STATUS_EXPIRED;
                        $lockedPayout->save();

                        return [
                            'counted' => false,
                            'expired' => true,
                            'attempts' => (int) $lockedPayout->challenge_attempts,
                        ];
                    }

                    $lockedPayout->challenge_attempts = min(
                        5,
                        ((int) $lockedPayout->challenge_attempts) + 1
                    );

                    if ($lockedPayout->challenge_attempts >= 5) {
                        $lockedPayout->status = BitcoinPayout::STATUS_EXPIRED;
                    }

                    $lockedPayout->save();

                    return [
                        'counted' => true,
                        'expired' => $lockedPayout->status === BitcoinPayout::STATUS_EXPIRED,
                        'attempts' => (int) $lockedPayout->challenge_attempts,
                    ];
                });

                /*
                 * Record the security event without ever recording
                 * the authenticator code itself.
                 */
                try {
                    $activityLogger->log(
                        'bitcoin.payout_authorization_failed',
                        $request->user(),
                        'Developer API Bitcoin payout authorization failed.',
                        [
                            'payout_id' => $payout->id,
                            'payout_reference' => $payout->reference,
                            'api_key_id' => $apiKey->id,
                            'network' => $apiKey->network,
                            'challenge_attempts' => $attemptResult['attempts'],
                            'challenge_expired' => $attemptResult['expired'],
                        ],
                        $request
                    );
                } catch (Throwable $loggingException) {
                    report($loggingException);
                }

                // The fifth invalid code remains a failed authorization (422).
                // The rate limiter rejects the following request with 429.

                if (! $attemptResult['counted']) {
                    return $this->error(
                        'payout_not_authorizable',
                        'This payout is no longer awaiting authorization.',
                        409
                    );
                }

                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'payout_authorization_rejected',
                        'message' => 'The authenticator code is invalid or has already been used.',
                        'attempts_remaining' => max(
                            0,
                            5 - (int) $attemptResult['attempts']
                        ),
                    ],
                ], 422);
            }

            /*
             * All other reservation validation failures are returned
             * as validation errors without counting them as bad TOTP
             * attempts.
             */
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payout_authorization_rejected',
                    'message' => 'The payout could not be authorized.',
                    'details' => $exception->errors(),
                ],
            ], 422);

        } catch (Throwable $exception) {
            report($exception);

            return $this->error(
                'payout_authorization_failed',
                'The payout could not be authorized.',
                500
            );
        }
    }

    private function formatPayout(BitcoinPayout $payout): array
    {
        return [
            'id' => $payout->id,
            'reference' => $payout->reference,
            'network' => $payout->network,
            'recipient_address' => $payout->recipient_address,

            'amount_sats' => (int) $payout->amount_sats,
            'amount_btc' => $this->formatBtc(
                (int) $payout->amount_sats
            ),

            'estimated_fee_sats' => (int) $payout->fee_sats,
            'estimated_fee_btc' => $this->formatBtc(
                (int) $payout->fee_sats
            ),

            'total_debit_sats' => (int) $payout->total_debit_sats,
            'total_debit_btc' => $this->formatBtc(
                (int) $payout->total_debit_sats
            ),

            'fee_rate_sat_vbyte' => $payout->fee_rate_sat_vbyte,
            'estimated_vbytes' => $payout->estimated_vbytes,

            'status' => $payout->status,
            'txid' => $payout->txid,
            'confirmations' => (int) $payout->confirmations,

            'challenge_expires_at' => $payout->challenge_expires_at?->toISOString(),
            'authorized_at' => $payout->authorized_at?->toISOString(),
            'broadcast_at' => $payout->broadcast_at?->toISOString(),
            'confirmed_at' => $payout->confirmed_at?->toISOString(),

            'created_at' => $payout->created_at?->toISOString(),
            'updated_at' => $payout->updated_at?->toISOString(),
        ];
    }

    private function formatBtc(int $satoshis): string
    {
        return intdiv($satoshis, 100_000_000)
            . '.'
            . str_pad(
                (string) ($satoshis % 100_000_000),
                8,
                '0',
                STR_PAD_LEFT
            );
    }

    private function notFound(): JsonResponse
    {
        return $this->error(
            'payout_not_found',
            'The requested payout could not be found.',
            404
        );
    }

    private function scopePayoutsToApp($query, DeveloperApiKey $apiKey)
    {
        if ($apiKey->developer_app_id !== null) {
            return $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
        }

        // Legacy keys are account-scoped, not application-scoped. The
        // authenticated user and API-key network are applied by each caller.
        return $query;
    }

    private function error(
        string $code,
        string $message,
        int $status
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
