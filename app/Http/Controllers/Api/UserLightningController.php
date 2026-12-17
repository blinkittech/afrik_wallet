<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LightningPayment;
use App\Services\Activity\ActivityLogger;
use App\Services\Lightning\LightningWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserLightningController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $payments = LightningPayment::query()
            ->where('user_id', $request->user()->getKey())
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json(['success' => true, 'data' => $payments->through(fn (LightningPayment $payment) => $this->present($payment))]);
    }

    public function show(Request $request, int $payment): JsonResponse
    {
        $record = LightningPayment::query()
            ->where('user_id', $request->user()->getKey())
            ->whereKey($payment)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    public function createInvoice(Request $request, LightningWalletService $lightning): JsonResponse
    {
        $data = $request->validate([
            'amount_sats' => ['required', 'integer', 'min:1'],
            'memo' => ['nullable', 'string', 'max:200'],
        ]);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'An Idempotency-Key header containing a UUID is required.']);
        }
        $alreadyExisted = LightningPayment::query()
            ->where('user_id', $request->user()->getKey())
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        try {
            $payment = $lightning->createReceiveInvoice($request->user(), (int) $data['amount_sats'], (string) ($data['memo'] ?? ''), ['source' => 'user_api'], $idempotencyKey);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('User Lightning invoice creation failed.', ['user_id' => $request->user()->getKey(), 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'lightning_unavailable', 'message' => 'Lightning invoice creation is temporarily unavailable.']], 503);
        }

        $pending = in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true);
        return response()->json([
            'success' => true,
            'message' => $pending ? 'Invoice creation is unresolved. Check this payment reference and do not retry with a new idempotency key.' : 'Lightning invoice created.',
            'data' => $this->present($payment),
        ], $pending ? 202 : ($alreadyExisted ? 200 : 201));
    }

    public function preparePayment(Request $request, LightningWalletService $lightning): JsonResponse
    {
        $data = $request->validate(['payment_request' => ['required', 'string', 'max:5000']]);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'An Idempotency-Key header containing a UUID is required.']);
        }
        $alreadyExisted = LightningPayment::query()
            ->where('user_id', $request->user()->getKey())
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        try {
            $payment = $lightning->prepareOutgoing($request->user(), $data['payment_request'], ['source' => 'user_api'], $idempotencyKey);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('User Lightning payment preparation failed.', ['user_id' => $request->user()->getKey(), 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'lightning_unavailable', 'message' => 'Lightning payment preparation is temporarily unavailable.']], 503);
        }

        return response()->json(['success' => true, 'message' => 'Payment prepared. Authorize with a fresh authenticator code to send.', 'data' => $this->present($payment)], $alreadyExisted ? 200 : 201);
    }

    public function authorizePayment(Request $request, int $payment, LightningWalletService $lightning): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $request->user();
        $record = LightningPayment::query()->where('user_id', $user->getKey())->whereKey($payment)->firstOrFail();
        $rateKey = 'user-lightning-2fa:'.$user->getKey().':'.$record->getKey().':'.$request->ip();

        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'authorization_rate_limited', 'message' => 'Too many authorization attempts. Try again later.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }

        try {
            $updated = $lightning->authorizeAndSend($user, (int) $record->getKey(), $data['code'], $request);
            RateLimiter::clear($rateKey);
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['code'] ?? [];
            if (collect($messages)->contains(fn (string $message): bool => str_contains(strtolower($message), 'authenticator code'))) {
                RateLimiter::hit($rateKey, 300);
            }
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('User Lightning payment authorization encountered an uncertain result.', ['user_id' => $user->getKey(), 'payment_id' => $record->getKey(), 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'lightning_result_unknown', 'message' => 'The payment result is being reconciled. Check the payment status before retrying.']], 202);
        }

        return response()->json(['success' => true, 'message' => 'Lightning payment authorization processed. Check status for final settlement.', 'data' => $this->present($updated)], 202);
    }

    public function cancelPayment(Request $request, int $payment, LightningWalletService $lightning): JsonResponse
    {
        try {
            $record = $lightning->cancelOutgoingPayment($request->user(), $payment, $request);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('User Lightning payment cancellation failed.', [
                'user_id' => $request->user()->getKey(),
                'payment_id' => $payment,
                'exception' => $exception::class,
            ]);
            return response()->json([
                'success' => false,
                'error' => ['code' => 'lightning_payment_cancel_unavailable', 'message' => 'The Lightning payment could not be cancelled. Refresh its status before retrying.'],
            ], 503);
        }

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    public function refresh(Request $request, int $payment, LightningWalletService $lightning): JsonResponse
    {
        $record = LightningPayment::query()->where('user_id', $request->user()->getKey())->whereKey($payment)->firstOrFail();
        try {
            $updated = $record->direction === LightningPayment::DIRECTION_INCOMING
                ? $lightning->refreshIncomingInvoice($request->user(), (int) $record->getKey())
                : $lightning->refreshOutgoingPayment($request->user(), (int) $record->getKey());
        } catch (Throwable $exception) {
            Log::warning('User Lightning status refresh failed.', ['user_id' => $request->user()->getKey(), 'payment_id' => $record->getKey(), 'exception' => $exception::class]);
            return response()->json([
                'success' => false,
                'error' => ['code' => 'lightning_status_unavailable', 'message' => 'The Lightning node status could not be refreshed. The existing payment state has not been changed.'],
                'data' => $this->present($record->fresh()),
            ], 503);
        }

        return response()->json(['success' => true, 'data' => $this->present($updated)]);
    }

    public function cancelInvoice(Request $request, int $payment, LightningWalletService $lightning): JsonResponse
    {
        try {
            $record = $lightning->cancelReceiveInvoice($request->user(), $payment, $request);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('User Lightning invoice cancellation failed.', ['user_id' => $request->user()->getKey(), 'payment_id' => $payment, 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'lightning_cancel_unavailable', 'message' => 'Invoice cancellation could not be confirmed. Refresh the invoice status before retrying.']], 503);
        }
        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    private function present(LightningPayment $payment): array
    {
        return [
            'id' => $payment->getKey(),
            'reference' => $payment->reference,
            'network' => $payment->network,
            'direction' => $payment->direction,
            'payment_hash' => str_starts_with((string) $payment->payment_request, 'pending://') ? null : $payment->payment_hash,
            'payment_request' => str_starts_with((string) $payment->payment_request, 'pending://') ? null : $payment->payment_request,
            'amount_sats' => (int) $payment->amount_sats,
            'fee_limit_sats' => (int) $payment->fee_limit_sats,
            'estimated_fee_sats' => data_get($payment->metadata, 'fee_estimate.estimated_fee_sats'),
            'fee_sats' => (int) $payment->fee_sats,
            'total_debit_sats' => (int) $payment->total_debit_sats,
            'status' => $payment->status,
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'settled_at' => $payment->settled_at?->toIso8601String(),
            'failure_reason' => $payment->failure_reason,
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }
}
