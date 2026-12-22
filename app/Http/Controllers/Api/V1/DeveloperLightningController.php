<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeveloperApiKey;
use App\Models\LightningPayment;
use App\Models\DeveloperLightningApiRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\Developer\DeveloperLightningApiService;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use RuntimeException;
use Throwable;

class DeveloperLightningController extends Controller
{
    public function status(Request $request, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            return response()->json(['success' => true, 'data' => $service->status($this->apiKey($request))]);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_status_unavailable', 'Lightning readiness could not be determined.', 503);
        }
    }

    public function balance(Request $request, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            return response()->json(['success' => true, 'data' => $service->balance($request->user(), $this->apiKey($request))]);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_balance_unavailable', 'The Lightning balance is temporarily unavailable.', 503);
        }
    }

    public function createInvoice(Request $request, DeveloperLightningApiService $service): JsonResponse
    {
        $key = $this->idempotencyKey($request);
        if ($key instanceof JsonResponse) {
            return $key;
        }

        $validated = $request->validate([
            'amount_sats' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'memo' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $apiKey = $this->apiKey($request);
            $service->assertAccess($request->user(), $apiKey);
            $payment = $service->createInvoice(
                $request->user(), $apiKey,
                (int) $validated['amount_sats'],
                (string) ($validated['memo'] ?? ''),
                $key,
                $request
            );

            $unresolved = in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true);
            return response()->json([
                'success' => true,
                'data' => $this->formatPayment($payment),
            ], $unresolved ? 202 : ($payment->wasRecentlyCreated ? 201 : 200));
        } catch (ValidationException $exception) {
            return $this->validationError($exception);
        } catch (ConflictHttpException $exception) {
            return $this->error('idempotency_conflict', $exception->getMessage(), 409);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            $reference = $this->requestReference($request, 'receive_invoice');
            if ($reference === null) {
                return $this->error('lightning_unavailable', 'Lightning invoice creation is currently unavailable.', 503);
            }
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'invoice_creation_outcome_unknown',
                    'message' => 'The invoice creation result is uncertain. Do not create another invoice until this request is reconciled.',
                    'request_reference' => $reference,
                ],
            ], 503);
        }
    }

    public function preparePayment(Request $request, DeveloperLightningApiService $service): JsonResponse
    {
        $key = $this->idempotencyKey($request);
        if ($key instanceof JsonResponse) {
            return $key;
        }

        $validated = $request->validate([
            'payment_request' => ['required', 'string', 'min:20', 'max:5000'],
        ]);

        try {
            $apiKey = $this->apiKey($request);
            $service->assertAccess($request->user(), $apiKey);
            $payment = $service->preparePayment(
                $request->user(), $apiKey,
                $validated['payment_request'], $key, $request
            );

            return response()->json([
                'success' => true,
                'message' => 'Lightning invoice decoded. Review and authorize it with Google Authenticator before AFRIK sends the payment.',
                'data' => $this->formatPayment($payment),
            ], $payment->wasRecentlyCreated ? 201 : 200);
        } catch (ValidationException $exception) {
            return $this->validationError($exception);
        } catch (ConflictHttpException $exception) {
            return $this->error('idempotency_conflict', $exception->getMessage(), 409);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            $reference = $this->requestReference($request, 'send_payment');
            if ($reference === null) {
                return $this->error('payment_preparation_failed', 'The Lightning payment could not be prepared.', 503);
            }
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'payment_preparation_outcome_unknown',
                    'message' => 'The payment preparation result is uncertain. Check this request reference before retrying.',
                    'request_reference' => $reference,
                ],
            ], 503);
        }
    }

    public function index(Request $request, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            $validated = $request->validate([
                'direction' => ['sometimes', Rule::in(['incoming', 'outgoing'])],
                'status' => ['sometimes', 'string', 'max:24'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            ]);

            $paginator = $service->listPayments(
                $request->user(), $this->apiKey($request), $validated,
                (int) ($validated['per_page'] ?? 20)
            );

            return response()->json([
                'success' => true,
                'data' => $paginator->getCollection()->map(fn (LightningPayment $payment) => $this->formatPayment($payment))->values(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        } catch (ValidationException $exception) {
            return $this->validationError($exception);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_payments_unavailable', 'Lightning payment history is temporarily unavailable.', 503);
        }
    }

    public function show(Request $request, int $payment, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            $record = $service->payment($request->user(), $this->apiKey($request), $payment, true);
            return response()->json(['success' => true, 'data' => $this->formatPayment($record)]);
        } catch (ModelNotFoundException) {
            return $this->error('lightning_payment_not_found', 'The Lightning payment could not be found.', 404);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_payment_unavailable', 'The Lightning payment status could not be refreshed.', 503);
        }
    }

    public function requestStatus(Request $request, string $reference, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            $record = $service->requestStatus($request->user(), $this->apiKey($request), $reference);
            $apiKey = $this->apiKey($request);
            $lightningNetwork = match ((string) $apiKey->network) {
                'main' => 'mainnet',
                'testnet4' => 'testnet4',
                default => '',
            };
            $payment = $record->lightning_payment_id && $lightningNetwork !== ''
                ? LightningPayment::query()
                    ->where('user_id', $request->user()->getKey())
                    ->where('network', $lightningNetwork)
                    ->find($record->lightning_payment_id)
                : null;

            return response()->json([
                'success' => true,
                'data' => [
                    'reference' => $record->reference,
                    'operation' => $record->operation,
                    'status' => $record->status,
                    'failure_code' => $record->failure_code,
                    'payment' => $payment ? $this->formatPayment($payment) : null,
                    'created_at' => $record->created_at?->toISOString(),
                    'updated_at' => $record->updated_at?->toISOString(),
                ],
            ]);
        } catch (ModelNotFoundException) {
            return $this->error('lightning_request_not_found', 'The Lightning API request could not be found.', 404);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_request_status_unavailable', 'The Lightning request status is temporarily unavailable.', 503);
        }
    }

    public function cancelPayment(Request $request, int $payment, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $apiKey = $this->apiKey($request);
            $service->assertAccess($request->user(), $apiKey);
            $record = $service->cancelPayment($request->user(), $apiKey, $payment, $request);
            return response()->json(['success' => true, 'data' => $this->formatPayment($record)]);
        } catch (ValidationException $exception) {
            return $this->validationError($exception);
        } catch (ModelNotFoundException) {
            return $this->error('lightning_payment_not_found', 'The Lightning payment could not be found.', 404);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_payment_cancel_unavailable', 'The Lightning payment could not be cancelled. Refresh its status before retrying.', 503);
        }
    }

    public function cancelInvoice(Request $request, int $payment, DeveloperLightningApiService $service): JsonResponse
    {
        try {
            $service->assertAccess($request->user(), $this->apiKey($request));
            $record = $service->cancelInvoice($request->user(), $this->apiKey($request), $payment, $request);
            return response()->json(['success' => true, 'data' => $this->formatPayment($record)]);
        } catch (ValidationException $exception) {
            return $this->validationError($exception);
        } catch (ModelNotFoundException) {
            return $this->error('lightning_payment_not_found', 'The Lightning invoice could not be found.', 404);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('invoice_cancellation_uncertain', 'AFRIK could not confirm invoice cancellation. Refresh its status before retrying.', 503);
        }
    }

    public function authorizePayment(
        Request $request,
        int $payment,
        DeveloperLightningApiService $service,
        ActivityLogger $activityLogger
    ): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        try {
            $apiKey = $this->apiKey($request);
            $service->assertAccess($request->user(), $apiKey);
            $rateKey = 'developer-lightning-2fa:' . $apiKey->id . ':' . $payment;

            if (RateLimiter::tooManyAttempts($rateKey, 5)) {
                $retry = RateLimiter::availableIn($rateKey);
                return $this->error('authorization_rate_limited', 'Too many Lightning authorization attempts. Retry later.', 429)
                    ->header('Retry-After', (string) $retry);
            }

            $record = $service->authorizePayment(
                $request->user(), $apiKey, $payment, $validated['code'], $request
            );

            if ($record->status === LightningPayment::STATUS_PENDING_2FA) {
                RateLimiter::hit($rateKey, 300);
            } else {
                RateLimiter::clear($rateKey);
            }

            $status = in_array($record->status, [
                LightningPayment::STATUS_IN_FLIGHT,
                LightningPayment::STATUS_UNKNOWN,
                LightningPayment::STATUS_SUCCEEDED,
            ], true) && ! $record->ledger_posted_at ? 202 : 200;

            return response()->json([
                'success' => true,
                'message' => $status === 202
                    ? 'The Lightning payment is being reconciled with LND. Do not submit it again.'
                    : 'Lightning payment authorization processed.',
                'data' => $this->formatPayment($record),
            ], $status);
        } catch (ValidationException $exception) {
            $messages = collect($exception->errors())->flatten()->map(fn ($message) => strtolower((string) $message));
            $invalidCode = $messages->contains(fn (string $message) =>
                str_contains($message, 'authenticator code is invalid')
                || str_contains($message, 'authenticator code has already been used')
            );
            $currentKey = $request->attributes->get('developer_api_key');
            if ($invalidCode && $currentKey instanceof DeveloperApiKey) {
                RateLimiter::hit('developer-lightning-2fa:' . $currentKey->id . ':' . $payment, 300);
                try {
                    $activityLogger->log(
                        'developer.lightning.payment_authorization_failed',
                        $request->user(),
                        'Developer API Lightning payment authorization failed TOTP verification.',
                        [
                            'payment_id' => $payment,
                            'api_key_id' => $currentKey->id,
                            'reason' => 'invalid_or_replayed_totp',
                        ],
                        $request
                    );
                } catch (Throwable $loggingException) {
                    report($loggingException);
                }
            }
            return $this->validationError($exception);
        } catch (ModelNotFoundException) {
            return $this->error('lightning_payment_not_found', 'The Lightning payment could not be found.', 404);
        } catch (HttpException $exception) {
            return $this->error('lightning_not_permitted', $exception->getMessage(), 403);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('lightning_authorization_uncertain', 'The payment authorization could not be confirmed. Check the payment status before retrying.', 503);
        }
    }

    private function requestReference(Request $request, string $operation): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '') {
            return null;
        }

        $query = DeveloperLightningApiRequest::query()
            ->where('user_id', $request->user()->getKey())
            ->where('operation', $operation)
            ->where('idempotency_hash', hash('sha256', $key));
        $apiKey = $request->attributes->get('developer_api_key');
        if ($apiKey instanceof DeveloperApiKey) {
            $query->where('developer_app_id', $apiKey->developer_app_id)
                ->where('network', $apiKey->network);
        }
        return $query->value('reference');
    }

    private function apiKey(Request $request): DeveloperApiKey
    {
        $key = $request->attributes->get('developer_api_key');
        if (! $key instanceof DeveloperApiKey) {
            throw new HttpException(403, 'A valid Developer API key is required.');
        }
        return $key;
    }

    private function idempotencyKey(Request $request): string|JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (strlen($key) < 8 || strlen($key) > 120 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $key)) {
            return $this->error('invalid_idempotency_key', 'Provide an Idempotency-Key header containing 8 to 120 valid characters.', 400);
        }
        return $key;
    }

    private function formatPayment(LightningPayment $payment): array
    {
        $data = [
            'id' => $payment->id,
            'reference' => $payment->reference,
            'network' => $payment->network,
            'direction' => $payment->direction,
            'payment_hash' => str_starts_with((string) $payment->payment_request, 'pending://') ? null : $payment->payment_hash,
            'amount_sats' => (int) $payment->amount_sats,
            'amount_btc' => $this->formatBtc((int) $payment->amount_sats),
            'fee_limit_sats' => (int) $payment->fee_limit_sats,
            'estimated_fee_sats' => data_get($payment->metadata, 'fee_estimate.estimated_fee_sats'),
            'fee_sats' => (int) $payment->fee_sats,
            'total_debit_sats' => (int) $payment->total_debit_sats,
            'status' => $payment->status,
            'expires_at' => $payment->expires_at?->toISOString(),
            'authorized_at' => $payment->authorized_at?->toISOString(),
            'settled_at' => $payment->settled_at?->toISOString(),
            'ledger_posted_at' => $payment->ledger_posted_at?->toISOString(),
            'ledger_posted' => $payment->ledger_posted_at !== null,
            'failure_reason' => $payment->failure_reason,
            'created_at' => $payment->created_at?->toISOString(),
            'updated_at' => $payment->updated_at?->toISOString(),
        ];

        if ($payment->direction === LightningPayment::DIRECTION_INCOMING) {
            $data['payment_request'] = str_starts_with((string) $payment->payment_request, 'pending://') ? null : $payment->payment_request;
        }

        if ($payment->direction === LightningPayment::DIRECTION_OUTGOING) {
            $data['challenge_expires_at'] = $payment->challenge_expires_at?->toISOString();
        }

        return $data;
    }

    private function formatBtc(int $sats): string
    {
        return intdiv($sats, 100_000_000) . '.' . str_pad((string) ($sats % 100_000_000), 8, '0', STR_PAD_LEFT);
    }

    private function validationError(ValidationException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'validation_failed',
                'message' => 'The Lightning request could not be validated.',
                'details' => $exception->errors(),
            ],
        ], 422);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
