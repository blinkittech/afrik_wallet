<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Collections\BitcoinCollectionSessionService;
use App\Models\BitcoinCollectionSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class BitcoinCollectionSessionsController extends Controller
{
    public function store(Request $request, BitcoinCollectionSessionService $sessions): JsonResponse
    {
        $data = $request->validate([
            'owner_user_id' => ['required', 'uuid', Rule::exists('users', 'uuid')],
            'source' => ['required', Rule::in(['personal', 'payment_link', 'woocommerce'])],
            'network' => ['required', Rule::in(['main', 'testnet4'])],
            'amount' => ['required', 'string', 'max:40', 'regex:/^(0|[1-9][0-9]*)(\.[0-9]+)?$/'],
            'currency' => ['required', 'string', 'size:3'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'developer_app_id' => ['nullable', 'integer', 'min:1'],
            'developer_api_key_id' => ['required_if:source,woocommerce', 'nullable', 'integer', 'min:1'],
            'expires_in_minutes' => ['sometimes', 'integer', 'in:30'],
        ]);

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $idempotencyKey)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'invalid_idempotency_key', 'message' => 'A valid Idempotency-Key header is required.'],
            ], 400);
        }

        try {
            $owner = User::query()->where('uuid', $data['owner_user_id'])->firstOrFail();
            $session = $sessions->create(
                $owner,
                $data['source'],
                $data['network'],
                $data['amount'],
                strtoupper($data['currency']),
                $idempotencyKey,
                $data['reference'] ?? null,
                $data['description'] ?? null,
                isset($data['developer_app_id']) ? (int) $data['developer_app_id'] : null,
                30,
                null,
                isset($data['developer_api_key_id']) ? (int) $data['developer_api_key_id'] : null,
            );

            return response()->json([
                'success' => true,
                'data' => $this->format($session),
            ], $session->wasRecentlyCreated ? 201 : 200);
        } catch (ConflictHttpException $exception) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'collection_conflict', 'message' => $exception->getMessage()],
            ], 409);
        } catch (HttpExceptionInterface $exception) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'collection_not_permitted', 'message' => $exception->getMessage()],
            ], $exception->getStatusCode());
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'invalid_collection_quote', 'message' => $exception->getMessage()],
            ], 422);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json([
                'success' => false,
                'error' => ['code' => 'collection_unavailable', 'message' => 'A Bitcoin collection session could not be created.'],
            ], 503);
        }
    }

    public function show(string $uuid): JsonResponse
    {
        $session = BitcoinCollectionSession::query()
            ->with('walletAddress')
            ->where('uuid', $uuid)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->format($session)]);
    }

    private function format(BitcoinCollectionSession $session): array
    {
        return [
            'id' => $session->uuid,
            'owner_user_id' => $session->owner_user_id,
            'developer_app_id' => $session->developer_app_id,
            'developer_api_key_id' => $session->developer_api_key_id,
            'source' => $session->source,
            'network' => $session->network,
            'status' => $session->status,
            'reference' => $session->reference,
            'description' => $session->description,
            'amount' => [
                'currency' => $session->currency,
                'requested_minor' => (int) $session->requested_amount_minor,
                'fee_minor' => (int) $session->fee_amount_minor,
                'total_minor' => (int) $session->total_amount_minor,
                'currency_exponent' => (int) $session->currency_exponent,
            ],
            'bitcoin' => [
                'address' => $session->walletAddress?->address,
                'requested_sats' => (int) $session->requested_amount_sats,
                'fee_sats' => (int) $session->fee_amount_sats,
                'total_sats' => (int) $session->total_amount_sats,
                'btc_usd_rate' => (string) $session->btc_usd_rate,
                'fiat_rate_milli' => (int) $session->fiat_rate_milli,
                'fiat_rate_source' => $session->fiat_rate_source,
                'fiat_rate_retrieved_at' => $session->fiat_rate_retrieved_at?->toIso8601String(),
                'btc_price_retrieved_at' => $session->btc_price_retrieved_at?->toIso8601String(),
            ],
            'fee_rate_bps' => (int) $session->fee_rate_bps,
            'fee_settled_at' => $session->fee_settled_at?->toIso8601String(),
            'expires_at' => $session->expires_at?->toIso8601String(),
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }
}
