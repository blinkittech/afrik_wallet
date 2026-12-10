<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Activity\ActivityLogger;
use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BtcMobileMoneyExternalFundingService;
use App\Services\Bitcoin\BtcMobileMoneyQuoteService;
use App\Services\Bitcoin\BtcMobileMoneyTransferService;
use App\Services\Lightning\LightningMobileMoneyFundingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserMobileMoneyController extends Controller
{
    public function rates(BtcMobileMoneyQuoteService $quotes): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $quotes->rates()]);
        } catch (Throwable $exception) {
            Log::warning('Mobile Money rates are temporarily unavailable.', ['exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'rates_unavailable', 'message' => 'Current exchange rates are temporarily unavailable.']], 503);
        }
    }

    public function preview(Request $request, BtcMobileMoneyQuoteService $quotes): JsonResponse
    {
        $data = $request->validate([
            'amount_mode' => ['required', 'in:BTC,XAF'],
            'amount' => ['required', 'string', 'max:30'],
        ]);

        try {
            return response()->json(['success' => true, 'data' => $quotes->preview($data['amount_mode'], $data['amount'])]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Mobile Money quote preview failed.', ['exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'quote_unavailable', 'message' => 'A current quote is temporarily unavailable.']], 503);
        }
    }

    public function quote(Request $request, BtcMobileMoneyQuoteService $quotes, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'operator' => ['required', 'string', 'in:MTN,ORANGE,mtn,orange'],
            'phone' => ['required', 'string', 'max:30'],
            'amount_mode' => ['required', 'in:BTC,XAF'],
            'amount' => ['required', 'string', 'max:30'],
            'wallet_source' => ['nullable', 'string', 'in:onchain,lightning'],
            'funding_source' => ['nullable', 'string', 'in:internal,external'],
        ]);

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: Str::uuid()));
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'The Idempotency-Key header must be a UUID.']);
        }
        $requestHash = hash('sha256', json_encode([
            'operator' => strtoupper($data['operator']),
            'phone' => preg_replace('/[\s()+-]/', '', $data['phone']),
            'amount_mode' => strtoupper($data['amount_mode']),
            'amount' => trim($data['amount']),
            'wallet_source' => $data['wallet_source'] ?? 'onchain',
            'funding_source' => $data['funding_source'] ?? 'internal',
        ], JSON_THROW_ON_ERROR));

        $existing = BtcMobileMoneyPayout::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            if ((string) $existing->user_id !== (string) $request->user()->getKey()) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key has already been used.']], 409);
            }
            if (($existing->metadata['user_api']['request_hash'] ?? null) !== $requestHash) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_payload_mismatch', 'message' => 'This idempotency key was already used with a different quote request.']], 409);
            }
            return response()->json(['success' => true, 'data' => $this->present($existing)], 200);
        }

        try {
            $payout = $quotes->create(
                $request->user(),
                $data['operator'],
                $data['phone'],
                $data['amount_mode'],
                $data['amount'],
                $data['wallet_source'] ?? 'onchain',
                $data['funding_source'] ?? 'internal',
                ['source' => 'user_api', 'user_api' => ['request_hash' => $requestHash]],
                $idempotencyKey
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            $duplicate = BtcMobileMoneyPayout::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($duplicate && (string) $duplicate->user_id !== (string) $request->user()->getKey()) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_conflict', 'message' => 'This idempotency key has already been used.']], 409);
            }
            if ($duplicate && ($duplicate->metadata['user_api']['request_hash'] ?? null) !== $requestHash) {
                return response()->json(['success' => false, 'error' => ['code' => 'idempotency_payload_mismatch', 'message' => 'This idempotency key was already used with a different quote request.']], 409);
            }
            if ($duplicate) {
                return response()->json(['success' => true, 'data' => $this->present($duplicate)], 200);
            }
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Mobile Money quote creation failed.', ['user_id' => $request->user()->getKey(), 'exception' => $exception::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'quote_unavailable', 'message' => 'A Mobile Money quote is temporarily unavailable.']], 503);
        }

        $activity->log('mobile_money.quote_created', $request->user(), 'A Cameroon BTC-to-XAF Mobile Money quote was created.', [
            'payout_id' => $payout->getKey(),
            'reference' => $payout->reference,
            'network' => $payout->network,
            'wallet_source' => $payout->wallet_source,
            'operator' => $payout->operator,
            'recipient_phone_suffix' => substr((string) $payout->recipient_phone, -4),
            'amount_sats' => $payout->amount_sats,
            'requested_xaf' => $payout->requested_xaf,
            'payout_xaf' => $payout->payout_xaf,
            'idempotency_key' => $idempotencyKey,
        ], $request);

        return response()->json([
            'success' => true,
            'message' => 'Quote created. Authorize it with your authenticator before funding or payout submission.',
            'data' => $this->present($payout),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $payouts = BtcMobileMoneyPayout::query()
            ->where('user_id', $request->user()->getKey())
            ->with('paymentAddress')
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json(['success' => true, 'data' => $payouts->through(fn (BtcMobileMoneyPayout $payout) => $this->present($payout))]);
    }

    public function show(Request $request, int $payout): JsonResponse
    {
        $record = BtcMobileMoneyPayout::query()
            ->where('user_id', $request->user()->getKey())
            ->with('paymentAddress')
            ->whereKey($payout)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    public function authorize(
        Request $request,
        int $payout,
        BtcMobileMoneyTransferService $transfers,
        BtcMobileMoneyExternalFundingService $externalFunding,
        LightningMobileMoneyFundingService $lightningFunding
    ): JsonResponse {
        $user = $request->user();
        $record = BtcMobileMoneyPayout::query()
            ->where('user_id', $user->getKey())
            ->whereKey($payout)
            ->firstOrFail();
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $rateKey = 'user-mobile-money-2fa:'.$user->getKey().':'.$record->getKey().':'.$request->ip();

        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'authorization_rate_limited', 'message' => 'Too many authorization attempts. Try again later.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }

        try {
            $updated = match ([$record->wallet_source, $record->funding_source]) {
                ['onchain', 'external'] => $externalFunding->authorize($user, (int) $record->getKey(), $data['code'], $request),
                ['lightning', 'external'] => $lightningFunding->authorizeAndCreateInvoice($user, (int) $record->getKey(), $data['code']),
                default => $transfers->authorizeAndSubmit($user, (int) $record->getKey(), $data['code'], $request),
            };
            RateLimiter::clear($rateKey);
            $updated->loadMissing('paymentAddress');
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['code'] ?? [];
            if (collect($messages)->contains(fn (string $message): bool => str_contains(strtolower($message), 'authenticator code') || str_contains(strtolower($message), 'already been used'))) {
                RateLimiter::hit($rateKey, 300);
                BtcMobileMoneyPayout::query()->whereKey($record->getKey())
                    ->where('user_id', $user->getKey())
                    ->where('status', BtcMobileMoneyPayout::STATUS_PENDING_2FA)
                    ->increment('challenge_attempts');
            }
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Mobile Money authorization encountered an uncertain provider result.', ['user_id' => $user->getKey(), 'payout_id' => $record->getKey(), 'exception' => $exception::class]);
            return response()->json([
                'success' => false,
                'error' => ['code' => 'payout_result_unknown', 'message' => 'The transfer result is being reconciled. Check its status before submitting another request.'],
                'data' => $this->present($record->fresh('paymentAddress')),
            ], 202);
        }

        $terminal = in_array($updated->status, [BtcMobileMoneyPayout::STATUS_SETTLED, BtcMobileMoneyPayout::STATUS_FAILED], true);
        return response()->json([
            'success' => true,
            'message' => $this->authorizationMessage($updated),
            'data' => $this->present($updated),
        ], $terminal ? 200 : 202);
    }

    private function authorizationMessage(BtcMobileMoneyPayout $payout): string
    {
        return match ([$payout->wallet_source, $payout->funding_source]) {
            ['onchain', 'external'] => 'A unique Bitcoin payment address has been created. Send the exact amount and wait for the required confirmations.',
            ['lightning', 'external'] => 'A fixed-value Lightning invoice has been created. Pay it before expiry.',
            default => match ($payout->status) {
                BtcMobileMoneyPayout::STATUS_SETTLED => 'The Mobile Money payout has settled.',
                BtcMobileMoneyPayout::STATUS_FAILED => 'The provider confirmed that the payout failed. Check the refund status before retrying.',
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN => 'The provider result is uncertain and is being reconciled. Do not submit another payout.',
                default => 'The payout request has been accepted and is processing.',
            },
        };
    }

    private function present(BtcMobileMoneyPayout $payout): array
    {
        return [
            'id' => $payout->getKey(),
            'reference' => $payout->reference,
            'network' => $payout->network,
            'wallet_source' => $payout->wallet_source,
            'funding_source' => $payout->funding_source,
            'operator' => $payout->operator,
            'recipient_phone' => $payout->recipient_phone,
            'amount_sats' => (int) $payout->amount_sats,
            'payout_xaf' => (int) $payout->payout_xaf,
            'status' => $payout->status,
            'provider_status' => $payout->provider_status,
            'provider_reference' => $payout->provider_reference,
            'payment_address' => $payout->paymentAddress?->address,
            'lightning_payment_request' => $payout->lightning_payment_request,
            'payment_expires_at' => $payout->payment_expires_at?->toIso8601String(),
            'lightning_expires_at' => $payout->lightning_expires_at?->toIso8601String(),
            'quote_expires_at' => $payout->quote_expires_at?->toIso8601String(),
            'settled_at' => $payout->settled_at?->toIso8601String(),
            'refunded_at' => $payout->refunded_at?->toIso8601String(),
            'failure_reason' => $payout->failure_reason,
            'created_at' => $payout->created_at?->toIso8601String(),
        ];
    }
}
