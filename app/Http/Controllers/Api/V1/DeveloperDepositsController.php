<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BitcoinTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeveloperDepositsController extends Controller
{
    private const STATUSES = [
        'detected',
        'confirming',
        'confirmed',
        'credited',
        'orphaned',
        'reorg_review',
    ];

    /**
     * List incoming Bitcoin deposits belonging to the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => [
                'nullable',
                'string',
                Rule::in(self::STATUSES),
            ],
            'txid' => [
                'nullable',
                'string',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $apiKey = $request->attributes->get('developer_api_key');

        $query = BitcoinTransaction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network);

        if ($apiKey->developer_app_id !== null) {
            // App-scoped credentials can only see deposits received at an
            // address assigned to that exact application.
            $query->whereHas('walletAddress', function ($address) use ($apiKey): void {
                $address->where('developer_app_id', $apiKey->developer_app_id);
            });
        } else {
            // Legacy developer keys predate app-owned receiving addresses.
            // Preserve visibility of legacy deposits without a wallet address,
            // while keeping any linked address restricted to the legacy pool.
            $query->where(function ($scope): void {
                $scope->whereNull('wallet_address_id')
                    ->orWhereHas('walletAddress', function ($address): void {
                        $address->whereNull('developer_app_id');
                    });
            });
        }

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

        $paginator->through(
            fn (BitcoinTransaction $deposit): array =>
                $this->formatDeposit($deposit)
        );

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

    /**
     * Retrieve one deposit belonging to the authenticated user.
     */
    public function show(
        Request $request,
        int $deposit
    ): JsonResponse {
        $apiKey = $request->attributes->get('developer_api_key');

        $query = BitcoinTransaction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('network', $apiKey->network)
            ->whereKey($deposit);

        if ($apiKey->developer_app_id !== null) {
            $query->whereHas('walletAddress', function ($address) use ($apiKey): void {
                $address->where('developer_app_id', $apiKey->developer_app_id);
            });
        } else {
            $query->where(function ($scope): void {
                $scope->whereNull('wallet_address_id')
                    ->orWhereHas('walletAddress', function ($address): void {
                        $address->whereNull('developer_app_id');
                    });
            });
        }

        $record = $query->first();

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

    /**
     * Format a deposit without exposing internal metadata.
     */
    private function formatDeposit(
        BitcoinTransaction $deposit
    ): array {
        $amountSats = (int) $deposit->amount_sats;

        $wholeBtc = intdiv($amountSats, 100_000_000);
        $remainingSats = $amountSats % 100_000_000;

        return [
            'id' => (int) $deposit->id,
            'txid' => $deposit->txid,
            'vout' => (int) $deposit->vout,
            'amount_sats' => $amountSats,
            'amount_btc' => sprintf(
                '%d.%08d',
                $wholeBtc,
                $remainingSats
            ),
            'network' => $deposit->network,
            'confirmations' => (int) $deposit->confirmations,
            'confirmations_required' => max(
                1,
                (int) config('bitcoin.deposit_confirmations', 1)
            ),
            'status' => $deposit->status,
            'block_hash' => $deposit->block_hash,
            'block_height' => $deposit->block_height !== null
                ? (int) $deposit->block_height
                : null,
            'detected_at' => $deposit->detected_at?->toISOString(),
            'confirmed_at' => $deposit->confirmed_at?->toISOString(),
            'credited_at' => $deposit->credited_at?->toISOString(),
            'created_at' => $deposit->created_at?->toISOString(),
        ];
    }
}
