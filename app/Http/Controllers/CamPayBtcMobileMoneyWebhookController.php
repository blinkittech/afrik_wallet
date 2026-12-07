<?php

namespace App\Http\Controllers;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Throwable;

class CamPayBtcMobileMoneyWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        BtcMobileMoneySettlementService $settlement
    ): JsonResponse {
        /*
         * 1. Verify the CamPay JWT signature.
         */
        $secret = (string) config('services.campay.webhook_key');

        if ($secret === '') {
            Log::critical('CamPay BTC webhook rejected: webhook key is not configured.');

            return response()->json([
                'ok' => false,
                'message' => 'Webhook authentication is not configured.',
            ], 503);
        }

        $jwt = (string) $request->input('signature', '');

        if (! $this->verifyJwt($jwt, $secret)) {
            Log::warning('CamPay BTC webhook rejected: invalid signature.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Invalid webhook signature.',
            ], 401);
        }

        /*
         * 2. Validate the callback fields.
         *
         * CamPay's reference is the provider reference.
         * external_reference is AFRIK's own transfer reference.
         */
        $externalReference = trim((string) $request->input('external_reference'));
        $providerReference = trim((string) $request->input('reference'));
        $status = strtoupper(trim((string) $request->input('status')));
        $currency = strtoupper(trim((string) $request->input('currency')));
        $operator = strtoupper(trim((string) $request->input('operator')));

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
                'callback_amount' => $request->input('amount'),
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
        $callbackPhone = $request->input('phone_number');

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
            $callbackState = DB::transaction(function () use ($payout, $providerReference, $status, $request): array {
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
                    'provider_response' => $request->except(['signature']),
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
        $callbackData = $request->except(['signature']);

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

    /**
     * Verify a compact JWT signed with HS256.
     */
    private function verifyJwt(string $jwt, string $secret): bool
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            return false;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson = $this->base64UrlDecode($encodedHeader);
        $payloadJson = $this->base64UrlDecode($encodedPayload);
        $signature = $this->base64UrlDecode($encodedSignature);

        if (
            $headerJson === null
            || $payloadJson === null
            || $signature === null
        ) {
            return false;
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);

        if (! is_array($header) || ! is_array($claims)) {
            return false;
        }

        if (($header['alg'] ?? null) !== 'HS256') {
            return false;
        }

        $expectedSignature = hash_hmac(
            'sha256',
            $encodedHeader . '.' . $encodedPayload,
            $secret,
            true
        );

        if (! hash_equals($expectedSignature, $signature)) {
            return false;
        }

        $now = time();

        if (isset($claims['nbf']) && $now < (int) $claims['nbf']) {
            return false;
        }

        if (isset($claims['exp']) && $now >= (int) $claims['exp']) {
            return false;
        }

        return true;
    }

    private function base64UrlDecode(string $value): ?string
    {
        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;

        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($value, true);

        return $decoded === false ? null : $decoded;
    }
}
