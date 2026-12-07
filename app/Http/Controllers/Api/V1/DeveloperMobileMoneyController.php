<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BtcMobileMoneyPayout;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperMobileMoneyApiRequest;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperMobileMoneyApiService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ForbiddenHttpException;
use Throwable;

class DeveloperMobileMoneyController extends Controller
{
    public function quote(Request $request, DeveloperMobileMoneyApiService $service): JsonResponse
    {
        $key = $this->idempotencyKey($request);
        if ($key instanceof JsonResponse) return $key;

        $validated = $request->validate([
            'operator' => ['required', Rule::in(['MTN', 'ORANGE'])],
            'phone' => ['required', 'string', 'max:30'],
            'amount_mode' => ['required', Rule::in(['BTC', 'XAF'])],
            'amount_btc' => ['required_if:amount_mode,BTC', 'nullable', 'numeric', 'gt:0', 'string', 'regex:/^\d{1,8}(\.\d{1,8})?$/'],
            'amount_xaf' => ['required_if:amount_mode,XAF', 'nullable', 'integer', 'gt:0', 'string', 'regex:/^\d{1,12}$/'],
            'wallet_source' => ['sometimes', Rule::in(['onchain', 'lightning'])],
            'funding_source' => ['prohibited'],
        ]);

        try {
            $apiKey = $this->apiKey($request);
            $mode = strtoupper($validated['amount_mode']);
            $amount = $mode === 'BTC' ? $validated['amount_btc'] : $validated['amount_xaf'];
            $payout = $service->createQuote($request->user(), $apiKey, [
                'operator' => $validated['operator'],
                'phone' => $validated['phone'],
                'amount_mode' => $mode,
                'amount' => $amount,
                'wallet_source' => $validated['wallet_source'] ?? 'onchain',
                'funding_source' => 'internal',
            ], $key, $request);

            return response()->json([
                'success' => true,
                'message' => 'Quote created. Review the recipient, amount and fees, then authorize with Google Authenticator.',
                'data' => $this->format($payout),
            ], $payout->wasRecentlyCreated ? 201 : 200);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        } catch (ConflictHttpException $e) {
            $reference = DeveloperMobileMoneyApiRequest::query()->where('user_id', $request->user()->getKey())
                ->where('operation', 'create_quote')->where('idempotency_hash', hash('sha256', $key))->value('reference');
            return response()->json(['success' => false, 'error' => [
                'code' => 'idempotency_conflict', 'message' => $e->getMessage(), 'request_reference' => $reference,
            ]], 409);
        } catch (ForbiddenHttpException $e) {
            return $this->error('mobile_money_not_permitted', $e->getMessage(), 403);
        } catch (Throwable $e) {
            report($e);
            $reference = DeveloperMobileMoneyApiRequest::query()->where('user_id', $request->user()->getKey())
                ->where('operation', 'create_quote')->where('idempotency_hash', hash('sha256', $key))->value('reference');
            return response()->json(['success' => false, 'error' => [
                'code' => 'mobile_money_quote_unavailable',
                'message' => 'The Mobile Money quote could not be confirmed. Retry only with the same Idempotency-Key and reconcile the request reference before creating another quote.',
                'request_reference' => $reference,
            ]], 503);
        }
    }

    public function index(Request $request, DeveloperMobileMoneyApiService $service): JsonResponse
    {
        try {
            $key = $this->apiKey($request);
            $service->assertAccess($request->user(), $key);
            $filters = $request->validate([
                'status' => ['sometimes', 'string', 'max:32'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            ]);
            $paginator = $service->list($request->user(), $key, $filters, (int) ($filters['per_page'] ?? 20));
            return response()->json([
                'success' => true,
                'data' => $paginator->getCollection()->map(fn (BtcMobileMoneyPayout $p) => $this->format($p))->values(),
                'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
            ]);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        } catch (ForbiddenHttpException $e) {
            return $this->error('mobile_money_not_permitted', $e->getMessage(), 403);
        } catch (Throwable $e) {
            report($e);
            return $this->error('mobile_money_unavailable', 'Mobile Money payout history is temporarily unavailable.', 503);
        }
    }

    public function requestStatus(Request $request, string $reference, DeveloperMobileMoneyApiService $service): JsonResponse
    {
        try {
            $key = $this->apiKey($request);
            $service->assertAccess($request->user(), $key);
            $record = $service->requestStatus($request->user(), $reference);
            $payout = $record->btc_mobile_money_payout_id
                ? $service->show($request->user(), $key, (int) $record->btc_mobile_money_payout_id)
                : null;
            return response()->json(['success' => true, 'data' => [
                'reference' => $record->reference, 'operation' => $record->operation,
                'status' => $record->status, 'failure_code' => $record->failure_code,
                'payout' => $payout ? $this->format($payout) : null,
                'created_at' => $record->created_at?->toISOString(),
                'updated_at' => $record->updated_at?->toISOString(),
            ]]);
        } catch (ModelNotFoundException) {
            return $this->error('mobile_money_request_not_found', 'The Mobile Money API request was not found.', 404);
        } catch (ForbiddenHttpException $e) {
            return $this->error('mobile_money_not_permitted', $e->getMessage(), 403);
        } catch (Throwable $e) {
            report($e);
            return $this->error('mobile_money_request_status_unavailable', 'The Mobile Money request status is temporarily unavailable.', 503);
        }
    }

    public function show(Request $request, int $payout, DeveloperMobileMoneyApiService $service): JsonResponse
    {
        try {
            $key = $this->apiKey($request);
            $service->assertAccess($request->user(), $key);
            return response()->json(['success' => true, 'data' => $this->format($service->show($request->user(), $key, $payout))]);
        } catch (ModelNotFoundException) {
            return $this->error('mobile_money_payout_not_found', 'The Mobile Money payout was not found.', 404);
        } catch (ForbiddenHttpException $e) {
            return $this->error('mobile_money_not_permitted', $e->getMessage(), 403);
        } catch (Throwable $e) {
            report($e);
            return $this->error('mobile_money_status_unavailable', 'The payout status is temporarily unavailable.', 503);
        }
    }

    public function authorize(Request $request, int $payout, DeveloperMobileMoneyApiService $service, ActivityLogger $activity): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);
        try {
            $key = $this->apiKey($request);
            $service->assertAccess($request->user(), $key);
            $rateKey = 'developer-mobile-money-2fa:' . $key->id . ':' . $payout;
            if (RateLimiter::tooManyAttempts($rateKey, 5)) {
                return $this->error('authorization_rate_limited', 'Too many authorization attempts. Retry later.', 429)
                    ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
            }
            $record = $service->authorize($request->user(), $key, $payout, $validated['code'], $request);
            RateLimiter::clear($rateKey);
            $activity->log('developer.mobile_money.authorization_requested', $request->user(),
                'A Cameroon Mobile Money payout authorization was submitted through the Developer API.',
                ['payout_id' => $record->id, 'reference' => $record->reference, 'status' => $record->status, 'api_key_id' => $key->id], $request);
            return response()->json([
                'success' => true,
                'message' => 'Authorization accepted. AFRIK will report success only after CamPay confirms delivery. Do not submit this payout again.',
                'data' => $this->format($record),
            ], in_array($record->status, [BtcMobileMoneyPayout::STATUS_SETTLED, BtcMobileMoneyPayout::STATUS_FAILED], true) ? 200 : 202);
        } catch (ValidationException $e) {
            $rateKey = isset($key) ? 'developer-mobile-money-2fa:' . $key->id . ':' . $payout : null;
            if ($rateKey) RateLimiter::hit($rateKey, 300);
            return $this->validationError($e);
        } catch (ModelNotFoundException) {
            return $this->error('mobile_money_payout_not_found', 'The Mobile Money payout was not found.', 404);
        } catch (ForbiddenHttpException $e) {
            return $this->error('mobile_money_not_permitted', $e->getMessage(), 403);
        } catch (Throwable $e) {
            report($e);
            return $this->error('mobile_money_authorization_uncertain', 'The authorization outcome could not be confirmed. Check the payout status before retrying.', 503);
        }
    }

    private function apiKey(Request $request): DeveloperApiKey
    {
        $key = $request->attributes->get('developer_api_key');
        if (! $key instanceof DeveloperApiKey) throw new ForbiddenHttpException('A valid Developer API key is required.');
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

    private function format(BtcMobileMoneyPayout $p): array
    {
        return [
            'id' => $p->id, 'reference' => $p->reference, 'request_reference' => data_get($p->metadata, 'developer_api.request_reference'), 'network' => $p->network,
            'wallet_source' => $p->wallet_source, 'funding_source' => $p->funding_source,
            'operator' => $p->operator, 'recipient_phone' => $p->recipient_phone,
            'amount_sats' => (int) $p->amount_sats, 'amount_btc' => number_format(((int) $p->amount_sats) / 100000000, 8, '.', ''),
            'currency' => 'XAF', 'gross_xaf' => (int) $p->gross_xaf,
            'provider_fee_xaf' => (int) $p->provider_fee_xaf, 'platform_fee_xaf' => (int) $p->platform_fee_xaf,
            'payout_xaf' => (int) $p->payout_xaf, 'status' => $p->status,
            'funding_status' => $p->funding_status, 'provider_status' => $p->provider_status,
            'provider_reference' => $p->provider_reference,
            'authorized_at' => $p->authorized_at?->toISOString(), 'settled_at' => $p->settled_at?->toISOString(),
            'ledger_posted' => $p->ledger_posted_at !== null, 'ledger_posted_at' => $p->ledger_posted_at?->toISOString(),
            'failure_reason' => $p->failure_reason, 'refunded_at' => $p->refunded_at?->toISOString(),
            'provider_checked_at' => $p->provider_checked_at?->toISOString(), 'quote_expires_at' => $p->quote_expires_at?->toISOString(),
            'created_at' => $p->created_at?->toISOString(), 'updated_at' => $p->updated_at?->toISOString(),
        ];
    }

    private function validationError(ValidationException $e): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => 'validation_failed', 'message' => 'The Mobile Money request could not be validated.', 'details' => $e->errors()]], 422);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
