<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Models\BitcoinTransaction;
use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LightningPayment;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use App\Services\Bitcoin\BitcoinTransactionHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CustomerWalletController extends Controller
{
    private function network(): string
    {
        return (string) config('bitcoin.network', 'testnet4');
    }

    public function show(Request $request): JsonResponse
    {
        $wallet = Wallet::query()
            ->where('user_id', $request->user()->getKey())
            ->where('asset', 'BTC')
            ->where('network', $this->network())
            ->first();

        if (! $wallet) {
            return response()->json(['success' => true, 'data' => ['wallet' => null, 'message' => 'No Bitcoin wallet has been created for this account yet.']]);
        }

        $address = $wallet->activeAddress()->latest('id')->first();
        return response()->json(['success' => true, 'data' => ['wallet' => [
            'id' => $wallet->id,
            'asset' => $wallet->asset,
            'network' => $wallet->network,
            'status' => $wallet->status,
            'receiving_address' => $address?->address,
            'created_at' => $wallet->created_at?->toISOString(),
        ]]]);
    }

    public function balance(Request $request, BitcoinBalanceService $balances): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $balances->getSummary($request->user(), $this->network())]);
    }

    public function receiveAddress(Request $request, BitcoinDepositAddressService $addresses): JsonResponse
    {
        try {
            $address = $addresses->getOrCreateAddress($request->user());
            return response()->json(['success' => true, 'data' => [
                'address' => $address->address,
                'network' => $address->network,
                'address_type' => $address->address_type,
                'status' => $address->status,
                'created_at' => $address->created_at?->toISOString(),
                'confirmations_required' => max(1, (int) config('bitcoin.deposit_confirmations', 1)),
            ]]);
        } catch (Throwable $exception) {
            Log::warning('Customer API could not retrieve a Bitcoin receiving address.', [
                'user_id' => $request->user()->getKey(),
                'exception' => $exception::class,
            ]);
            return response()->json(['success' => false, 'error' => ['code' => 'receiving_address_unavailable', 'message' => 'A receiving address is temporarily unavailable. Please retry shortly.']], 503);
        }
    }

    public function transactions(Request $request, BitcoinTransactionHistoryService $history): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', 'in:deposit,withdrawal,mobile_money,lightning_receive,lightning_send'],
            'status' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        // A customer may have separate Bitcoin Core and LND network wallets.
        // History is user-scoped and includes both, with the network on each row.
        $page = $history->paginate($request->user(), null, $filters, (int) ($filters['per_page'] ?? 20));
        return response()->json(['success' => true, 'data' => [
            'transactions' => $page->items(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]]);
    }

    public function deposits(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:detected,confirming,confirmed,credited,orphaned,reorg_review'],
            'txid' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = DB::table('bitcoin_transactions')
            ->where('user_id', $request->user()->getKey())
            ->where('network', $this->network())
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['txid']), fn ($q) => $q->where('txid', $filters['txid']))
            ->orderByRaw('COALESCE(detected_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json(['success' => true, 'data' => [
            'deposits' => collect($page->items())->map(fn ($row) => [
                'id' => $row->id,
                'txid' => $row->txid,
                'vout' => $row->vout,
                'amount_sats' => (int) $row->amount_sats,
                'amount_btc' => number_format(((int) $row->amount_sats) / 100000000, 8, '.', ''),
                'network' => $row->network,
                'confirmations' => (int) $row->confirmations,
                'confirmations_required' => (int) ($row->confirmations_required ?? config('bitcoin.deposit_confirmations', 1)),
                'status' => $row->status,
                'block_hash' => $row->block_hash,
                'block_height' => $row->block_height,
                'detected_at' => $row->detected_at,
                'confirmed_at' => $row->confirmed_at,
                'credited_at' => $row->credited_at,
                'created_at' => $row->created_at,
            ])->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]]);
    }

    public function showDeposit(Request $request, int $deposit): JsonResponse
    {
        $record = BitcoinTransaction::query()
            ->where('user_id', $request->user()->getKey())
            ->where('network', $this->network())
            ->whereKey($deposit)
            ->first();

        if (! $record) {
            return response()->json(['success' => false, 'error' => ['code' => 'deposit_not_found']], 404);
        }

        return response()->json(['success' => true, 'data' => ['deposit' => [
            'id' => $record->id,
            'txid' => $record->txid,
            'vout' => $record->vout,
            'amount_sats' => $record->amount_sats,
            'amount_btc' => number_format($record->amount_sats / 100000000, 8, '.', ''),
            'network' => $record->network,
            'confirmations' => $record->confirmations,
            'status' => $record->status,
            'block_hash' => $record->block_hash,
            'block_height' => $record->block_height,
            'detected_at' => $record->detected_at?->toISOString(),
            'confirmed_at' => $record->confirmed_at?->toISOString(),
            'credited_at' => $record->credited_at?->toISOString(),
        ]]]);
    }

    public function showTransaction(Request $request, string $type, string $reference): JsonResponse
    {
        $userId = $request->user()->getKey();
        $network = $this->network();

        $record = match ($type) {
            'deposit' => BitcoinTransaction::query()->where('user_id', $userId)->where('network', $network)->where('txid', $reference)->first(),
            'withdrawal' => BitcoinPayout::query()->where('user_id', $userId)->where('network', $network)->where('reference', $reference)->first(),
            'mobile_money' => BtcMobileMoneyPayout::query()->where('user_id', $userId)->where('network', $network)->where('reference', $reference)->first(),
            'lightning_receive' => LightningPayment::query()->where('user_id', $userId)->where('network', (string) config('bitcoin.lightning.network'))->where('direction', 'incoming')->where('reference', $reference)->first(),
            'lightning_send' => LightningPayment::query()->where('user_id', $userId)->where('network', (string) config('bitcoin.lightning.network'))->where('direction', 'outgoing')->where('reference', $reference)->first(),
            default => null,
        };

        if (! $record) {
            return response()->json(['success' => false, 'error' => ['code' => 'transaction_not_found']], 404);
        }

        $transaction = match (true) {
            $record instanceof BitcoinTransaction => [
                'id' => $record->id, 'reference' => $record->txid, 'network' => $record->network,
                'amount_sats' => $record->amount_sats, 'fee_sats' => 0, 'status' => $record->status,
                'txid' => $record->txid, 'confirmations' => $record->confirmations,
                'block_height' => $record->block_height, 'detected_at' => $record->detected_at?->toISOString(),
                'confirmed_at' => $record->confirmed_at?->toISOString(), 'credited_at' => $record->credited_at?->toISOString(),
            ],
            $record instanceof BitcoinPayout => [
                'id' => $record->id, 'reference' => $record->reference, 'network' => $record->network,
                'amount_sats' => $record->amount_sats, 'fee_sats' => $record->fee_sats,
                'total_debit_sats' => $record->total_debit_sats, 'status' => $record->status,
                'txid' => $record->txid, 'created_at' => $record->created_at?->toISOString(),
                'confirmed_at' => $record->confirmed_at?->toISOString(),
            ],
            $record instanceof BtcMobileMoneyPayout => [
                'id' => $record->id, 'reference' => $record->reference, 'network' => $record->network,
                'operator' => $record->operator, 'recipient_phone' => $record->recipient_phone,
                'amount_sats' => $record->amount_sats, 'payout_xaf' => $record->payout_xaf,
                'status' => $record->status, 'provider_status' => $record->provider_status,
                'created_at' => $record->created_at?->toISOString(), 'settled_at' => $record->settled_at?->toISOString(),
            ],
            $record instanceof LightningPayment => [
                'id' => $record->id, 'reference' => $record->reference, 'network' => $record->network,
                'direction' => $record->direction, 'payment_request' => $record->payment_request,
                'amount_sats' => $record->amount_sats, 'fee_sats' => $record->fee_sats,
                'total_debit_sats' => $record->total_debit_sats, 'status' => $record->status,
                'expires_at' => $record->expires_at?->toISOString(), 'settled_at' => $record->settled_at?->toISOString(),
            ],
            default => [],
        };

        return response()->json(['success' => true, 'data' => ['type' => $type, 'transaction' => $transaction]]);
    }
}
