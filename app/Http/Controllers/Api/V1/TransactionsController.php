<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Bitcoin\BitcoinTransactionHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransactionsController extends Controller
{
    public function index(
        Request $request,
        BitcoinTransactionHistoryService $history
    ): JsonResponse {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(['deposit', 'withdrawal', 'mobile_money'])],
            'status' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $apiKey = $request->attributes->get('developer_api_key');
        $paginator = $history->paginate(
            $request->user(),
            $apiKey->network,
            $validated,
            (int) ($validated['per_page'] ?? 20),
            $apiKey
        );

        $paginator->through(static function ($transaction): array {
            return [
                'id' => (int) $transaction->id,
                'type' => $transaction->type,
                'reference' => $transaction->reference,
                'network' => $transaction->network,
                'currency' => $transaction->currency ?? 'BTC',
                'amount_sats' => (int) $transaction->amount_sats,
                'fee_sats' => (int) $transaction->fee_sats,
                'status' => $transaction->status,
                'txid' => $transaction->txid,
                'confirmations' => (int) $transaction->confirmations,
                'payout_xaf' => (int) ($transaction->payout_xaf ?? 0),
                'operator' => $transaction->operator,
                'occurred_at' => $transaction->occurred_at,
                'confirmed_at' => $transaction->confirmed_at,
                'credited_at' => $transaction->credited_at,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
