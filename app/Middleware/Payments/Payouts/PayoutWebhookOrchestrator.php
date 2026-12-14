<?php

namespace App\Middleware\Payments\Payouts;

use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Provider-neutral webhook ingress. Canonical payout records are authoritative. */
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
                'provider' => $providerIdentifier,
                'ip' => $request->ip(),
            ]);
            return response()->json(['ok' => false, 'message' => 'Invalid webhook signature.'], 401);
        }

        try {
            $event = $provider->normalizeWebhook($payload);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['ok' => false, 'message' => 'Invalid provider event.'], 422);
        }

        if (isset($event['provider'])
            && ! hash_equals($providerIdentifier, strtolower(trim((string) $event['provider'])))) {
            return response()->json(['ok' => false, 'message' => 'Normalized provider identity mismatch.'], 409);
        }

        $externalReference = trim((string) ($event['external_reference'] ?? ''));
        $providerReference = trim((string) ($event['reference'] ?? ''));
        $status = strtoupper(trim((string) ($event['status'] ?? '')));
        $currency = strtoupper(trim((string) ($event['currency'] ?? '')));
        $operator = strtoupper(trim((string) ($event['operator'] ?? '')));

        if ($externalReference === ''
            || ! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)
            || ! in_array($currency, array_map('strtoupper', $provider->currencies()), true)
            || ! in_array($operator, array_map('strtoupper', $provider->operators()), true)) {
            return response()->json(['ok' => false, 'message' => 'Invalid callback data.'], 422);
        }

        try {
            $callbackState = DB::transaction(function () use (
                $externalReference,
                $providerIdentifier,
                $providerReference,
                $status,
                $currency,
                $operator,
                $event
            ): array {
                $canonical = PayoutTransaction::query()
                    ->where('reference', $externalReference)
                    ->lockForUpdate()
                    ->first();

                if (! $canonical) {
                    $legacyExists = BtcMobileMoneyPayout::query()
                        ->where('reference', $externalReference)
                        ->exists();
                    Log::warning($legacyExists
                        ? 'Fiat payout webhook found a legacy payout without its required canonical transaction.'
                        : 'Fiat payout webhook references an unknown canonical transfer.', [
                        'provider' => $providerIdentifier,
                        'external_reference' => $externalReference,
                        'provider_reference' => $providerReference ?: null,
                    ]);
                    return ['error' => $legacyExists ? 'linkage' : 'unknown'];
                }

                if ($canonical->legacy_btc_mobile_money_payout_id === null) {
                    Log::critical('Canonical payout has no legacy settlement linkage.', [
                        'transfer_reference' => $canonical->reference,
                    ]);
                    return ['error' => 'linkage'];
                }

                $legacy = BtcMobileMoneyPayout::query()
                    ->whereKey($canonical->legacy_btc_mobile_money_payout_id)
                    ->lockForUpdate()
                    ->first();

                if (! $legacy || ! hash_equals((string) $legacy->reference, (string) $canonical->reference)) {
                    Log::critical('Canonical payout legacy linkage is missing or inconsistent.', [
                        'transfer_reference' => $canonical->reference,
                        'legacy_payout_id' => $canonical->legacy_btc_mobile_money_payout_id,
                    ]);
                    return ['error' => 'linkage'];
                }

                $assignedProvider = strtolower(trim((string) $canonical->provider));
                if ($assignedProvider === '' || ! hash_equals($assignedProvider, $providerIdentifier)) {
                    Log::critical('Fiat payout webhook provider does not match canonical provider assignment.', [
                        'transfer_reference' => $canonical->reference,
                        'callback_provider' => $providerIdentifier,
                        'payout_provider' => $assignedProvider ?: null,
                    ]);
                    return ['error' => 'provider'];
                }

                if (strtolower(trim((string) $legacy->provider)) !== $assignedProvider) {
                    Log::critical('Canonical and legacy payout provider assignments disagree.', [
                        'transfer_reference' => $canonical->reference,
                    ]);
                    return ['error' => 'integrity'];
                }

                $expectedCurrency = strtoupper((string) $canonical->currency_code);
                $expectedOperator = strtoupper((string) $canonical->operator);
                $expectedRail = strtolower((string) $canonical->payout_rail);
                $recipient = is_array($canonical->recipient_details)
                    ? (string) ($canonical->recipient_details['phone'] ?? $canonical->recipient_reference ?? '')
                    : (string) $canonical->recipient_reference;

                if ($expectedRail !== 'mobile_money'
                    || $expectedCurrency === ''
                    || $currency !== $expectedCurrency
                    || $operator !== $expectedOperator
                    || $expectedCurrency !== strtoupper((string) (config('middleware.market.currency_by_country')[strtoupper((string) $canonical->country_code)] ?? ''))
                    || $canonical->country_code !== $legacy->country_code
                    || $canonical->operator !== $legacy->operator
                    || (int) $canonical->recipient_amount_minor !== (int) $legacy->payout_xaf
                    || (int) $canonical->gross_amount_minor !== (int) $legacy->gross_xaf
                    || preg_replace('/\D+/', '', $recipient) !== preg_replace('/\D+/', '', (string) $legacy->recipient_phone)) {
                    Log::critical('Canonical payout corridor or legacy settlement projection is inconsistent.', [
                        'transfer_reference' => $canonical->reference,
                        'provider' => $providerIdentifier,
                    ]);
                    return ['error' => 'integrity'];
                }

                $callbackPhone = $event['to'] ?? null;
                if (is_string($callbackPhone) && $callbackPhone !== ''
                    && preg_replace('/\D+/', '', $callbackPhone) !== preg_replace('/\D+/', '', $recipient)) {
                    Log::critical('Fiat payout webhook recipient mismatch.', [
                        'provider' => $providerIdentifier,
                        'transfer_reference' => $canonical->reference,
                    ]);
                    return ['error' => 'recipient'];
                }

                if ($providerReference !== '') {
                    foreach ([$canonical->provider_reference, $legacy->provider_reference] as $storedReference) {
                        if ($storedReference !== null && ! hash_equals((string) $storedReference, $providerReference)) {
                            return ['error' => 'reference'];
                        }
                    }

                    $referenceInUse = PayoutTransaction::query()
                        ->where('provider_reference', $providerReference)
                        ->whereKeyNot($canonical->getKey())
                        ->exists();
                    if ($referenceInUse) {
                        return ['error' => 'reference'];
                    }
                }

                if ($canonical->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                    return ['ignored' => true, 'legacy' => $legacy];
                }

                if ($canonical->reservation_released_at !== null
                    || ! in_array($canonical->status, [
                        PayoutTransaction::STATUS_PROCESSING,
                        PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                        PayoutTransaction::STATUS_AMOUNT_MISMATCH,
                    ], true)) {
                    return ['ignored' => true, 'legacy' => $legacy];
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

                // Mirror provider callback state into the legacy compatibility projection
                // without allowing its observer to overwrite canonical state mid-transition.
                $legacyUpdates = $updates;
                if (($updates['status'] ?? null) === PayoutTransaction::STATUS_PROCESSING) {
                    $legacyUpdates['status'] = BtcMobileMoneyPayout::STATUS_PROCESSING;
                }
                $legacy->forceFill($legacyUpdates)->saveQuietly();

                return ['ignored' => false, 'legacy' => $legacy->fresh(), 'canonical' => $canonical->fresh()];
            }, 3);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Fiat payout webhook canonical processing failed.', [
                'provider' => $providerIdentifier,
                'external_reference' => $externalReference,
                'provider_reference' => $providerReference ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Webhook processing failed.'], 500);
        }

        if (isset($callbackState['error'])) {
            return match ($callbackState['error']) {
                'unknown' => response()->json(['ok' => false, 'message' => 'Unknown transfer reference.'], 404),
                'linkage' => response()->json(['ok' => false, 'message' => 'Canonical payout linkage is unavailable.'], 409),
                'provider' => response()->json(['ok' => false, 'message' => 'Provider does not match this transfer.'], 409),
                'reference' => response()->json(['ok' => false, 'message' => 'Provider reference mismatch.'], 409),
                'recipient' => response()->json(['ok' => false, 'message' => 'Recipient does not match the transfer.'], 422),
                default => response()->json(['ok' => false, 'message' => 'Payout integrity check failed.'], 409),
            };
        }

        if ($callbackState['ignored']) {
            return response()->json([
                'ok' => true,
                'processed' => false,
                'message' => 'Transfer is already finalized or is not awaiting provider confirmation.',
            ]);
        }

        /** @var BtcMobileMoneyPayout $payout */
        $payout = $callbackState['legacy'];
        /** @var PayoutTransaction $canonical */
        $canonical = $callbackState['canonical'];
        try {
            if ($status === 'SUCCESSFUL') {
                $this->settlement->settle(
                    $canonical->fresh(),
                    app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical->fresh(), $event)
                );
            } elseif ($status === 'FAILED') {
                $this->settlement->fail(
                    $canonical->fresh(),
                    app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical->fresh(), $event)
                );
            }

            return response()->json([
                'ok' => true,
                'processed' => in_array($status, ['SUCCESSFUL', 'FAILED'], true),
                'status' => $status,
                'transfer_reference' => $payout->reference,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('Fiat payout webhook settlement failed.', [
                'provider' => $providerIdentifier,
                'transfer_reference' => $payout->reference,
                'provider_reference' => $providerReference ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Settlement processing failed.'], 500);
        }
    }
}
