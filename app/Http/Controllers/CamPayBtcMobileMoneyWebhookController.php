<?php

namespace App\Http\Controllers;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use App\Services\Providers\FiatPayoutProviderRegistry;
use App\Services\Providers\FiatPayoutWebhookProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Throwable;

class CamPayBtcMobileMoneyWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        BtcMobileMoneySettlementService $settlement,
        FiatPayoutProviderRegistry $providers
    ): JsonResponse {
        /* Provider-specific callback authentication stays inside the adapter. */
        try {
            $provider = $providers->get('campay');
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['ok' => false, 'message' => 'Payment provider is unavailable.'], 503);
        }

        if (! $provider instanceof FiatPayoutWebhookProvider) {
            return response()->json(['ok' => false, 'message' => 'Provider webhook verification is unsupported.'], 503);
        }

        if (! $provider->verifyWebhook($request->all())) {
            Log::warning('CamPay BTC webhook rejected: invalid signature.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Invalid webhook signature.',
            ], 401);
        }

        $event = $provider->normalizeWebhook($request->all());

        /*
         * 2. Validate the callback fields.
         *
         * CamPay's reference is the provider reference.
         * external_reference is AFRIK's own transfer reference.
         */
        $externalReference = trim((string) ($event['external_reference'] ?? ''));
        $providerReference = trim((string) ($event['reference'] ?? ''));
        $status = strtoupper(trim((string) ($event['status'] ?? '')));
        $currency = strtoupper(trim((string) ($event['currency'] ?? '')));
        $operator = strtoupper(trim((string) ($event['operator'] ?? '')));

        if (
            $externalReference === ''
            || ! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)
            || $currency !== 'XAF'
            || ! in_array($operator, ['MTN', 'ORANGE'], true)
        ) {
            return response()->json([
                'ok' => false,
                'message' => 'Invalid callback data.',
            ], 422);
        }

        /*
         * 3. Find AFRIK's payout using its own reference.
         */
        $payout = BtcMobileMoneyPayout::query()
            ->where('reference', $externalReference)
            ->first();

        if (! $payout) {
            Log::warning('CamPay BTC webhook references an unknown AFRIK payout.', [
                'external_reference' => $externalReference,
                'provider_reference' => $providerReference,
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Unknown transfer reference.',
            ], 404);
        }

        /*
         * 4. Verify the callback matches the original quote.
         */
        if ($operator !== strtoupper((string) $payout->operator)) {
            Log::critical('CamPay BTC webhook details do not match the AFRIK payout.', [
                'transfer_reference' => $payout->reference,
                'callback_amount' => $event['amount'] ?? null,
                'expected_amount' => $payout->payout_xaf,
                'callback_operator' => $operator,
                'expected_operator' => $payout->operator,
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Callback details do not match the transfer.',
            ], 422);
        }

        /*
         * If CamPay supplies the recipient phone, verify it too.
         */
        $callbackPhone = $event['to'] ?? null;

        if (
            is_string($callbackPhone)
            && $callbackPhone !== ''
            && preg_replace('/\D+/', '', $callbackPhone)
                !== preg_replace('/\D+/', '', (string) $payout->recipient_phone)
        ) {
            Log::critical('CamPay BTC webhook phone number mismatch.', [
                'transfer_reference' => $payout->reference,
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Recipient does not match the transfer.',
            ], 422);
        }

        /*
         * 5-7. Lock the payout while checking its provider identity and
         * recording the callback. Concurrent duplicate callbacks therefore
         * cannot replace a different provider reference or revive a final state.
         */
        try {
            $callbackState = DB::transaction(function () use ($payout, $providerReference, $status, $event): array {
                $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

                if ($providerReference !== '' && $locked->provider_reference !== null
                    && ! hash_equals((string) $locked->provider_reference, $providerReference)) {
                    throw new \RuntimeException('Provider reference mismatch.');
                }

                if ($locked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                    // A later stale/conflicting callback must not downgrade a
                    // provider-confirmed success or trigger an unsafe refund.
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

                // Never persist the JWT signature itself.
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
        } catch (\RuntimeException $exception) {
            Log::critical('CamPay BTC webhook provider reference conflict.', [
                'transfer_reference' => $payout->reference,
                'provider_reference' => $providerReference !== '' ? $providerReference : null,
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
        $callbackData = $event;

        /*
         * 8. Let the existing settlement service perform the
         * financial state transition. It is also used by polling.
         */
        try {
            if ($status === 'SUCCESSFUL') {
                $settlement->settle($payout->fresh(), $callbackData);
            } elseif ($status === 'FAILED') {
                $settlement->fail($payout->fresh(), $callbackData);
            }

            return response()->json([
                'ok' => true,
                'processed' => in_array($status, ['SUCCESSFUL', 'FAILED'], true),
                'status' => $status,
                'transfer_reference' => $payout->reference,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            Log::error('CamPay BTC webhook settlement failed.', [
                'transfer_reference' => $payout->reference,
                'provider_reference' => $providerReference !== '' ? $providerReference : null,
            ]);

            /*
             * Return a failure so CamPay can retry the callback.
             * The settlement service must remain idempotent.
             */
            return response()->json([
                'ok' => false,
                'message' => 'Settlement processing failed.',
            ], 500);
        }
    }

}
