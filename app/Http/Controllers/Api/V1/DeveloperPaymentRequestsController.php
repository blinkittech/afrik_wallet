<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperPaymentRequest;
use App\Services\Developer\DeveloperPaymentRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ForbiddenHttpException;
use Throwable;

class DeveloperPaymentRequestsController extends Controller
{
    /**
     * Create a new Bitcoin payment request.
     */
    public function store(
        Request $request,
        DeveloperPaymentRequestService $paymentRequestService
    ): JsonResponse {
        $idempotencyKey = trim(
            (string) $request->header('Idempotency-Key', '')
        );

        if (
            strlen($idempotencyKey) < 8
            || strlen($idempotencyKey) > 120
            || ! preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)
        ) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'invalid_idempotency_key',
                    'message' => 'Provide an Idempotency-Key header containing 8 to 120 letters, numbers, dots, underscores, colons or hyphens.',
                ],
            ], 400);
        }

        $validated = $request->validate([
            'amount_sats' => [
                'required',
                'integer',
                'min:1',
                'max:9223372036854775807',
            ],
            'reference' => [
                'nullable',
                'string',
                'max:120',
            ],
            'description' => [
                'nullable',
                'string',
                'max:500',
            ],
            'expires_in_minutes' => [
                'sometimes',
                'integer',
                'min:5',
                'max:1440',
            ],
        ]);

        /** @var DeveloperApiKey|null $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        if (! $apiKey) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'invalid_api_key',
                    'message' => 'A valid Developer API key is required.',
                ],
            ], 401);
        }

        try {
            $paymentRequest = $paymentRequestService->create(
                $request->user(),
                $apiKey,
                $validated,
                $idempotencyKey
            );

            $paymentRequest->load([
                'walletAddress',
            ]);

            return response()->json([
                'success' => true,
                'data' => $this->formatPaymentRequest($paymentRequest),
            ], $paymentRequest->wasRecentlyCreated ? 201 : 200);

        } catch (ConflictHttpException $exception) {
            // Idempotency conflicts and duplicate references return HTTP 409.
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payment_request_conflict',
                    'message' => $exception->getMessage(),
                ],
            ], 409);

        } catch (ForbiddenHttpException $exception) {
            // Developer accounts that are not active cannot create requests.
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'developer_account_unavailable',
                    'message' => 'An active Developer Mode account is required.',
                ],
            ], 403);

        } catch (RuntimeException $exception) {
            Log::warning(
                'Developer API payment request could not be created.',
                [
                    'user_id' => $request->user()?->getKey(),
                    'api_key_id' => $apiKey->id,
                    'exception' => $exception::class,
                ]
            );

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payment_request_unavailable',
                    'message' => 'A payment request could not be created at this time. Please retry shortly using the same Idempotency-Key.',
                ],
            ], 503);

        } catch (Throwable $exception) {
            Log::error(
                'Unexpected error while creating a Developer API payment request.',
                [
                    'user_id' => $request->user()?->getKey(),
                    'api_key_id' => $apiKey->id,
                    'exception' => $exception::class,
                ]
            );

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payment_request_error',
                    'message' => 'The payment request could not be processed.',
                ],
            ], 500);
        }
    }

    /**
     * List payment requests belonging to the authenticated developer.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    DeveloperPaymentRequest::STATUS_PENDING,
                    DeveloperPaymentRequest::STATUS_DETECTED,
                    DeveloperPaymentRequest::STATUS_PARTIALLY_PAID,
                    DeveloperPaymentRequest::STATUS_COMPLETED,
                    DeveloperPaymentRequest::STATUS_EXPIRED,
                    DeveloperPaymentRequest::STATUS_UNDERPAID,
                    DeveloperPaymentRequest::STATUS_OVERPAID,
                    DeveloperPaymentRequest::STATUS_REVIEW_REQUIRED,
                ]),
            ],
            'reference' => [
                'sometimes',
                'string',
                'max:120',
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        /** @var DeveloperApiKey $apiKey */
        $apiKey = $request->attributes->get('developer_api_key');

        $account = DeveloperAccount::query()
            ->where('user_id', $request->user()->getKey())
            ->first();

        if (! $account) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'developer_account_not_found',
                    'message' => 'The Developer Mode account could not be found.',
                ],
            ], 404);
        }

        $query = DeveloperPaymentRequest::query()
            ->where('developer_account_id', $account->id)
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network)
            ->when($apiKey->developer_app_id !== null, fn ($q) => $q->where('developer_app_id', $apiKey->developer_app_id), fn ($q) => $q->whereNull('developer_app_id'))
            ->with('walletAddress')
            ->withSum('creditedDeposits', 'amount_sats')
            ->withSum('pendingDeposits', 'amount_sats')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['reference'])) {
            $query->where('reference', $validated['reference']);
        }

        $paymentRequests = $query->paginate(
            (int) ($validated['per_page'] ?? 20)
        );

        $paymentRequests->getCollection()->transform(
            fn (DeveloperPaymentRequest $paymentRequest) =>
                $this->formatPaymentRequest($paymentRequest)
        );

        return response()->json([
            'success' => true,
            'data' => $paymentRequests->items(),
            'meta' => [
                'current_page' => $paymentRequests->currentPage(),
                'last_page' => $paymentRequests->lastPage(),
                'per_page' => $paymentRequests->perPage(),
                'total' => $paymentRequests->total(),
            ],
        ]);
    }

/**
 * Retrieve a payment request and its associated deposit history.
 */
public function show(
    Request $request,
    DeveloperPaymentRequest $paymentRequest
): JsonResponse {
    /** @var DeveloperApiKey $apiKey */
    $apiKey = $request->attributes->get('developer_api_key');

    $account = DeveloperAccount::query()
        ->where('user_id', $request->user()->getKey())
        ->first();

    if (! $account) {
        return $this->notFound();
    }

    // UUID route binding alone is not an authorization check.
    // Enforce ownership, developer account and API-key network.
    $paymentRequest = DeveloperPaymentRequest::query()
        ->whereKey($paymentRequest->getKey())
        ->where('developer_account_id', $account->id)
        ->where('user_id', $request->user()->getKey())
        ->where('network', $apiKey->network)
        ->when($apiKey->developer_app_id !== null, fn ($q) => $q->where('developer_app_id', $apiKey->developer_app_id), fn ($q) => $q->whereNull('developer_app_id'))
        ->with([
            'walletAddress',
            'deposits' => function ($query) {
                $query
                    ->orderByDesc('created_at')
                    ->orderByDesc('id');
            },
        ])
        ->withSum('creditedDeposits', 'amount_sats')
        ->withSum('pendingDeposits', 'amount_sats')
        ->first();

    if (! $paymentRequest) {
        return $this->notFound();
    }

    $data = $this->formatPaymentRequest($paymentRequest);

    $data['deposits'] = $paymentRequest->deposits
        ->map(function ($deposit) {
            return [
                'id' => $deposit->id,
                'txid' => $deposit->txid,
                'vout' => $deposit->vout,
                'amount_sats' => (int) $deposit->amount_sats,
                'amount_btc' => $this->formatBtc(
                    (int) $deposit->amount_sats
                ),
                'network' => $deposit->network,
                'confirmations' => (int) $deposit->confirmations,
                'status' => $deposit->status,
                'detected_at' => $deposit->detected_at?->toISOString(),
                'confirmed_at' => $deposit->confirmed_at?->toISOString(),
                'credited_at' => $deposit->credited_at?->toISOString(),
                'created_at' => $deposit->created_at?->toISOString(),
            ];
        })
        ->values();

    return response()->json([
        'success' => true,
        'data' => $data,
    ]);
}

    /**
     * Format a payment request without floating-point BTC calculations.
     */
    private function formatPaymentRequest(
        DeveloperPaymentRequest $paymentRequest
    ): array {
        $creditedAmount = (int) (
            $paymentRequest->credited_deposits_sum_amount_sats
            ?? $paymentRequest->credited_amount_sats
        );

        $pendingAmount = (int) (
            $paymentRequest->pending_deposits_sum_amount_sats
            ?? $paymentRequest->pending_amount_sats
        );

        return [
            'id' => $paymentRequest->uuid,
            'reference' => $paymentRequest->reference,
            'description' => $paymentRequest->description,

            'amount_sats' => (int) $paymentRequest->amount_sats,
            'amount_btc' => $this->formatBtc(
                (int) $paymentRequest->amount_sats
            ),

            'credited_amount_sats' => $creditedAmount,
            'credited_amount_btc' => $this->formatBtc($creditedAmount),

            'pending_amount_sats' => $pendingAmount,
            'pending_amount_btc' => $this->formatBtc($pendingAmount),

            'total_observed_amount_sats' => (
                $creditedAmount + $pendingAmount
            ),

            'network' => $paymentRequest->network,
            'address' => $paymentRequest->walletAddress?->address,
            'status' => $paymentRequest->status,

            'confirmations_required' => max(
                1,
                (int) config('bitcoin.deposit_confirmations', 1)
            ),

            'expires_at' => $paymentRequest->expires_at?->toISOString(),

            'first_payment_detected_at' => $paymentRequest
                ->first_payment_detected_at?->toISOString(),

            'completed_at' => $paymentRequest->completed_at?->toISOString(),
            'created_at' => $paymentRequest->created_at?->toISOString(),
        ];
    }

    /**
     * Convert satoshis to an exact eight-decimal BTC string.
     */
    private function formatBtc(int $satoshis): string
    {
        $whole = intdiv($satoshis, 100_000_000);
        $fraction = $satoshis % 100_000_000;

        return $whole . '.' . str_pad(
            (string) $fraction,
            8,
            '0',
            STR_PAD_LEFT
        );
    }

    /**
     * Return a consistent not-found response without exposing ownership.
     */
    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'payment_request_not_found',
                'message' => 'The requested payment request could not be found.',
            ],
        ], 404);
    }
}
