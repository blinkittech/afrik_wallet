<?php

namespace App\Middleware\Payments\Payouts;

use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Provider-neutral webhook ingress. PayoutTransaction is the sole lifecycle authority. */
class PayoutWebhookOrchestrator
{
    public function __construct(
        private readonly PayoutProviderRegistry $providers,
        private readonly PayoutSettlementGateway $settlement,
    ) {}

    public function handle(Request $request, string $providerIdentifier): JsonResponse
    {
        $providerIdentifier = strtolower(trim($providerIdentifier));
        try {
            $provider = $this->providers->get($providerIdentifier, false);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['ok' => false, 'message' => 'Payment provider is unavailable.'], 503);
        }
        if (! $provider instanceof PayoutWebhookHandler) {
            return response()->json(['ok' => false, 'message' => 'Provider webhook verification is unsupported.'], 503);
        }

        $payload = $request->all();
        if (! $provider->verifyWebhook($payload)) {
            Log::warning('Fiat payout webhook rejected because provider authentication failed.', [
                'provider' => $providerIdentifier, 'ip' => $request->ip(),
            ]);
            return response()->json(['ok' => false, 'message' => 'Invalid webhook signature.'], 401);
        }
        try {
            $event = $provider->normalizeWebhook($payload);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['ok' => false, 'message' => 'Invalid provider event.'], 422);
        }

        if (isset($event['provider']) && ! hash_equals($providerIdentifier, strtolower(trim((string) $event['provider'])))) {
            return response()->json(['ok' => false, 'message' => 'Normalized provider identity mismatch.'], 409);
        }
        $externalReference = trim((string) ($event['external_reference'] ?? ''));
        $providerReference = trim((string) ($event['reference'] ?? ''));
        $status = strtoupper(trim((string) ($event['status'] ?? '')));
        $currency = strtoupper(trim((string) ($event['currency'] ?? '')));
        $operator = strtoupper(trim((string) ($event['operator'] ?? '')));
        $supportedCurrencies = array_map('strtoupper', $provider->currencies());
        $supportedOperators = array_map('strtoupper', $provider->operators());
        if ($externalReference === ''
            || ! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)
            || ! in_array($currency, $supportedCurrencies, true)
            || ($supportedOperators !== [] && ! in_array($operator, $supportedOperators, true))) {
            return response()->json(['ok' => false, 'message' => 'Invalid callback data.'], 422);
        }

        try {
            $state = DB::transaction(function () use ($externalReference, $providerIdentifier, $providerReference, $status, $currency, $operator, $event): array {
                $canonical = PayoutTransaction::query()->where('reference', $externalReference)->lockForUpdate()->first();
                if (! $canonical) {
                    // A legacy payout without its canonical financial record is
                    // not eligible for webhook settlement. Distinguish this
                    // integrity conflict from a completely unknown reference.
                    $legacyExists = \App\Models\BtcMobileMoneyPayout::query()
                        ->where('reference', $externalReference)
                        ->exists();
                    return ['error' => $legacyExists ? 'legacy_without_canonical' : 'unknown'];
                }
                $assignedProvider = strtolower(trim((string) $canonical->provider));
                if ($assignedProvider === '' || ! hash_equals($assignedProvider, $providerIdentifier)) {
                    return ['error' => 'provider'];
                }
                $expectedCurrency = strtoupper((string) $canonical->currency_code);
                $expectedOperator = strtoupper((string) $canonical->operator);
                $expectedRail = strtolower((string) $canonical->payout_rail);
                if ($expectedCurrency === '' || $currency !== $expectedCurrency
                    || ($expectedOperator !== '' && $operator !== $expectedOperator)
                    || $expectedRail === '') {
                    return ['error' => 'integrity'];
                }

                $recipient = is_array($canonical->recipient_details)
                    ? (string) ($canonical->recipient_details['phone'] ?? $canonical->recipient_reference ?? '')
                    : (string) $canonical->recipient_reference;
                $callbackRecipient = $event['to'] ?? $event['recipient'] ?? null;
                if (is_string($callbackRecipient) && $callbackRecipient !== '' && $recipient !== '') {
                    $normalize = static fn (string $value): string => preg_replace('/\D+/', '', $value) ?? '';
                    if ($normalize($callbackRecipient) !== $normalize($recipient)) {
                        return ['error' => 'recipient'];
                    }
                }
                if ($providerReference !== '') {
                    if ($canonical->provider_reference !== null && ! hash_equals((string) $canonical->provider_reference, $providerReference)) {
                        return ['error' => 'reference'];
                    }
                    if (PayoutTransaction::query()->where('provider_reference', $providerReference)->whereKeyNot($canonical->getKey())->exists()) {
                        return ['error' => 'reference'];
                    }
                }
                if ($canonical->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                    return ['ignored' => true, 'canonical' => $canonical];
                }
                if ($canonical->reservation_released_at !== null || ! in_array($canonical->status, [
                    PayoutTransaction::STATUS_PROCESSING,
                    PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                    PayoutTransaction::STATUS_AMOUNT_MISMATCH,
                ], true)) {
                    return ['ignored' => true, 'canonical' => $canonical];
                }
                $updates = [
                    'provider_status' => $status,
                    'provider_checked_at' => now(),
                    'provider_response' => $event,
                ];
                if ($providerReference !== '') {
                    $updates['provider_reference'] = $providerReference;
                }
                if (in_array($status, ['PENDING', 'PROCESSING'], true)
                    && $canonical->status === PayoutTransaction::STATUS_PROVIDER_UNKNOWN) {
                    $updates['status'] = PayoutTransaction::STATUS_PROCESSING;
                }
                $canonical->forceFill($updates)->save();
                return ['ignored' => false, 'canonical' => $canonical->fresh()];
            }, 3);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Fiat payout webhook canonical processing failed.', [
                'provider' => $providerIdentifier, 'external_reference' => $externalReference,
                'provider_reference' => $providerReference ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Webhook processing failed.'], 500);
        }

        if (isset($state['error'])) {
            return match ($state['error']) {
                'unknown' => response()->json(['ok' => false, 'message' => 'Unknown transfer reference.'], 404),
                'legacy_without_canonical' => response()->json(['ok' => false, 'message' => 'Legacy payout has no canonical financial record and cannot be settled.'], 409),
                'provider' => response()->json(['ok' => false, 'message' => 'Provider does not match this transfer.'], 409),
                'reference' => response()->json(['ok' => false, 'message' => 'Provider reference mismatch.'], 409),
                'recipient' => response()->json(['ok' => false, 'message' => 'Recipient does not match the transfer.'], 422),
                default => response()->json(['ok' => false, 'message' => 'Payout integrity check failed.'], 409),
            };
        }
        if ($state['ignored']) {
            return response()->json(['ok' => true, 'processed' => false, 'message' => 'Transfer is already finalized or is not awaiting provider confirmation.']);
        }

        /** @var PayoutTransaction $canonical */
        $canonical = $state['canonical'];
        try {
            if ($status === 'SUCCESSFUL') {
                $this->settlement->settle($canonical->fresh(), app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical->fresh(), $event));
            } elseif ($status === 'FAILED') {
                $this->settlement->fail($canonical->fresh(), app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical->fresh(), $event));
            }
            return response()->json([
                'ok' => true,
                'processed' => in_array($status, ['SUCCESSFUL', 'FAILED'], true),
                'status' => $status,
                'transfer_reference' => $canonical->reference,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Fiat payout webhook settlement failed.', [
                'provider' => $providerIdentifier, 'transfer_reference' => $canonical->reference,
                'provider_reference' => $providerReference ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Settlement processing failed.'], 500);
        }
    }
}
