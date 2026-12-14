<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BitcoinTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserBitcoinDepositController extends Controller
{
    private const STATUSES = [
        'detected',
        'confirming',
        'confirmed',
        'credited',
        'orphaned',
        'reorg_review',
    ];

    /** List Layer 1 deposits belonging to the authenticated customer. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'txid' => ['nullable', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = BitcoinTransaction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('network', (string) config('bitcoin.network', 'testnet4'));

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['txid'])) {
            $query->where('txid', strtolower($validated['txid']));
        }

        $paginator = $query
            ->orderByRaw('COALESCE(detected_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $paginator->through(fn (BitcoinTransaction $deposit): array => $this->formatDeposit($deposit));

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

    /** Retrieve one Layer 1 deposit without exposing another customer's records. */
    public function show(Request $request, int $deposit): JsonResponse
    {
        $record = BitcoinTransaction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('network', (string) config('bitcoin.network', 'testnet4'))
            ->whereKey($deposit)
            ->first();

        if (!$record) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'deposit_not_found',
                    'message' => 'The requested deposit could not be found.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatDeposit($record),
        ]);
    }

    private function formatDeposit(BitcoinTransaction $deposit): array
    {
        $amountSats = (int) $deposit->amount_sats;

        return [
            'id' => (int) $deposit->id,
            'txid' => $deposit->txid,
            'vout' => (int) $deposit->vout,
            'amount_sats' => $amountSats,
            'amount_btc' => sprintf(
                '%d.%08d',
                intdiv($amountSats, 100_000_000),
                $amountSats % 100_000_000
            ),
            'network' => $deposit->network,
            'confirmations' => (int) $deposit->confirmations,
            'confirmations_required' => max(1, (int) config('bitcoin.deposit_confirmations', 1)),
            'status' => $deposit->credited_at !== null ? 'credited' : $deposit->status,
            'block_hash' => $deposit->block_hash,
            'block_height' => $deposit->block_height !== null ? (int) $deposit->block_height : null,
            'detected_at' => $deposit->detected_at?->toISOString(),
            'confirmed_at' => $deposit->confirmed_at?->toISOString(),
            'credited_at' => $deposit->credited_at?->toISOString(),
            'created_at' => $deposit->created_at?->toISOString(),
        ];
    }
}
