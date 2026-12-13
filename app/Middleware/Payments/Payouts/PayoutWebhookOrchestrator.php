<?php

namespace App\Middleware\Payments\Payouts;

use App\Models\BtcMobileMoneyPayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Provider-neutral ingress. Authentication and payload translation stay in each adapter. */
class PayoutWebhookOrchestrator
{
    public function __construct(
        private readonly PayoutProviderRegistry $providers,
        private readonly PayoutSettlementGateway $settlement,
    ) {}

    public function handle(Request $request, string $providerIdentifier): JsonResponse {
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

        if (
            $externalReference === ''
            || ! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)
            || ! in_array($currency, array_map('strtoupper', $provider->currencies()), true)
            || ! in_array($operator, array_map('strtoupper', $provider->operators()), true)
        ) {
            return response()->json(['ok' => false, 'message' => 'Invalid callback data.'], 422);
        }

        $payout = BtcMobileMoneyPayout::query()
            ->where('reference', $externalReference)
            ->first();

        if (! $payout) {
            Log::warning('Fiat payout webhook references an unknown transfer.', [
                'provider' => $providerIdentifier,
                'external_reference' => $externalReference,
                'provider_reference' => $providerReference ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Unknown transfer reference.'], 404);
        }

        // Provider identity is frozen at the one-time dispatch claim. Null is
        // accepted only for historical payouts created before this migration,
        // when CamPay was the sole registered provider.
        $storedProvider = strtolower(trim((string) $payout->provider));
        $legacyProvider = strtolower(trim((string) config('middleware.market.legacy_provider_identifier', '')));
        if ($storedProvider === '' && $legacyProvider !== '' && hash_equals($legacyProvider, $providerIdentifier)) {
            $storedProvider = $legacyProvider;
        }
        if ($storedProvider === '' || ! hash_equals($storedProvider, $providerIdentifier)) {
            Log::critical('Fiat payout webhook provider does not match the payout provider.', [
                'transfer_reference' => $payout->reference,
                'callback_provider' => $providerIdentifier,
                'payout_provider' => $storedProvider ?: null,
            ]);
            return response()->json(['ok' => false, 'message' => 'Provider does not match this transfer.'], 409);
        }

        $marketCurrencies = (array) config('middleware.market.currency_by_country', []);
        $expectedCurrency = strtoupper(trim((string) ($marketCurrencies[strtoupper((string) $payout->country_code)] ?? '')));
        if ($expectedCurrency === '' || $currency !== $expectedCurrency || $operator !== strtoupper((string) $payout->operator)) {
            Log::critical('Fiat payout webhook details do not match the authorized transfer.', [
                'provider' => $providerIdentifier,
                'transfer_reference' => $payout->reference,
                'callback_currency' => $currency,
                'callback_operator' => $operator,
            ]);
            return response()->json(['ok' => false, 'message' => 'Callback details do not match the transfer.'], 422);
        }

        $callbackPhone = $event['to'] ?? null;
        if (is_string($callbackPhone) && $callbackPhone !== ''
            && preg_replace('/\D+/', '', $callbackPhone) !== preg_replace('/\D+/', '', (string) $payout->recipient_phone)) {
            Log::critical('Fiat payout webhook recipient mismatch.', [
                'provider' => $providerIdentifier,
                'transfer_reference' => $payout->reference,
            ]);
            return response()->json(['ok' => false, 'message' => 'Recipient does not match the transfer.'], 422);
        }

        try {
            $callbackState = DB::transaction(function () use ($payout, $providerReference, $status, $event): array {
                $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

                if ($providerReference !== '' && $locked->provider_reference !== null
                    && ! hash_equals((string) $locked->provider_reference, $providerReference)) {
                    throw new RuntimeException('Provider reference mismatch.');
                }

                if ($locked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                    return ['ignored' => true, 'payout' => $locked];
                }

                if ($locked->reservation_released_at !== null
                    || ! in_array($locked->status, [
                        BtcMobileMoneyPayout::STATUS_PROCESSING,
                        BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                        BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    ], true)) {
                    return ['ignored' => true, 'payout' => $locked];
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
                    && $locked->status === BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN) {
                    $updates['status'] = BtcMobileMoneyPayout::STATUS_PROCESSING;
                }
                $locked->forceFill($updates)->save();

                return ['ignored' => false, 'payout' => $locked->fresh()];
            }, 3);
        } catch (RuntimeException $exception) {
            Log::critical('Fiat payout webhook provider reference conflict.', [
                'provider' => $providerIdentifier,
                'transfer_reference' => $payout->reference,
            ]);
            return response()->json(['ok' => false, 'message' => 'Provider reference mismatch.'], 409);
        }

        if ($callbackState['ignored']) {
            return response()->json([
                'ok' => true,
                'processed' => false,
                'message' => 'Transfer is already finalized or is not awaiting provider confirmation.',
            ]);
        }

        $payout = $callbackState['payout'];
        try {
            if ($status === 'SUCCESSFUL') {
                $this->settlement->settle($payout->fresh(), app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($payout->fresh(), $event));
            } elseif ($status === 'FAILED') {
                $this->settlement->fail($payout->fresh(), app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($payout->fresh(), $event));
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
