<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Collections\BitcoinCollectionLinkService;
use App\Models\BitcoinCollectionLink;
use App\Models\BitcoinCollectionSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class BitcoinCollectionLinksController extends Controller
{
    public function store(Request $request, BitcoinCollectionLinkService $links): JsonResponse
    {
        $data = $request->validate([
            'owner_user_id' => ['required', 'uuid', Rule::exists('users', 'uuid')],
            'amount' => ['required', 'string', 'max:40', 'regex:/^(0|[1-9][0-9]*)(\.[0-9]+)?$/'],
            'currency' => ['required', 'string', 'size:3'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $key)) {
            return $this->error('invalid_idempotency_key', 'A valid Idempotency-Key header is required.', 400);
        }

        try {
            $owner = User::query()->where('uuid', $data['owner_user_id'])->firstOrFail();
            $link = $links->create($owner, $data['amount'], strtoupper($data['currency']), $key, $data['description'] ?? null);
            return response()->json(['success' => true, 'data' => $this->formatLink($link)], $link->wasRecentlyCreated ? 201 : 200);
        } catch (ConflictHttpException $exception) {
            return $this->error('collection_link_conflict', $exception->getMessage(), 409);
        } catch (HttpExceptionInterface $exception) {
            return $this->error('collection_link_unavailable', $exception->getMessage(), $exception->getStatusCode());
        } catch (\InvalidArgumentException $exception) {
            return $this->error('invalid_collection_link', $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('collection_link_error', 'The fixed-amount collection link could not be created.', 503);
        }
    }

    public function index(Request $request, BitcoinCollectionLinkService $links): JsonResponse
    {
        $data = $request->validate([
            'owner_user_id' => ['required', 'uuid', Rule::exists('users', 'uuid')],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        return response()->json([
            'success' => true,
            'data' => $links->listForOwner($data['owner_user_id'], (int) ($data['limit'] ?? 50))->map(fn (BitcoinCollectionLink $link) => $this->formatLink($link))->values(),
        ]);
    }

    public function show(string $uuid, BitcoinCollectionLinkService $links): JsonResponse
    {
        $link = $links->findActive($uuid);
        return response()->json(['success' => true, 'data' => $this->formatLink($link)]);
    }

    public function disable(Request $request, string $uuid, BitcoinCollectionLinkService $links): JsonResponse
    {
        $data = $request->validate(['owner_user_id' => ['required', 'uuid', Rule::exists('users', 'uuid')]]);
        try {
            $link = $links->disable($data['owner_user_id'], $uuid);
            return response()->json(['success' => true, 'data' => $this->formatLink($link)]);
        } catch (HttpExceptionInterface $exception) {
            return $this->error('collection_link_not_found', $exception->getMessage(), $exception->getStatusCode());
        }
    }

    public function createSession(Request $request, string $uuid, BitcoinCollectionLinkService $links): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $key)) {
            return $this->error('invalid_idempotency_key', 'A valid Idempotency-Key header is required.', 400);
        }

        try {
            $link = $links->findActive($uuid);
            $session = $links->createSession($link, $key)->load('walletAddress');
            return response()->json(['success' => true, 'data' => $this->formatSession($session)], $session->wasRecentlyCreated ? 201 : 200);
        } catch (HttpExceptionInterface $exception) {
            return $this->error('collection_link_unavailable', $exception->getMessage(), $exception->getStatusCode());
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('collection_session_unavailable', 'A payment session could not be created for this collection link.', 503);
        }
    }

    private function formatLink(BitcoinCollectionLink $link): array
    {
        return [
            'id' => $link->uuid,
            'owner_user_id' => $link->owner_user_id,
            'network' => $link->network,
            'currency' => $link->currency,
            'amount_minor' => (int) $link->amount_minor,
            'currency_exponent' => (int) $link->currency_exponent,
            'description' => $link->description,
            'status' => $link->status,
            'created_at' => $link->created_at?->toIso8601String(),
            'disabled_at' => $link->disabled_at?->toIso8601String(),
        ];
    }

    private function formatSession(BitcoinCollectionSession $session): array
    {
        return [
            'id' => $session->uuid,
            'owner_user_id' => $session->owner_user_id,
            'developer_app_id' => $session->developer_app_id,
            'source' => $session->source,
            'network' => $session->network,
            'status' => $session->status,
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
        ];
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
