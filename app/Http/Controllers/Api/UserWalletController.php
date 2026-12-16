<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use App\Services\Bitcoin\BitcoinTransactionHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserWalletController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $network = config('bitcoin.network', 'testnet4');
        $wallet = Wallet::query()->where('user_id', $user->getKey())->where('asset', 'BTC')->where('network', $network)->first();
        $address = $wallet?->activeAddress()->latest('id')->first();
        return response()->json(['success' => true, 'data' => [
            'network' => $network,
            'lightning_network' => config('bitcoin.lightning.network'),
            'wallet' => $wallet ? [
                'id' => $wallet->id, 'asset' => $wallet->asset, 'network' => $wallet->network,
                'status' => $wallet->status, 'receiving_address' => $address?->address,
                'created_at' => $wallet->created_at?->toISOString(),
            ] : null,
        ]]);
    }

    public function balance(Request $request, BitcoinBalanceService $balances): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $balances->getSummary($request->user(), config('bitcoin.network', 'testnet4'))]);
    }

    public function address(Request $request, BitcoinDepositAddressService $addresses): JsonResponse
    {
        try {
            $address = $addresses->getOrCreateAddress($request->user());
            return response()->json(['success' => true, 'data' => [
                'address' => $address->address, 'network' => $address->network,
                'address_type' => $address->address_type, 'status' => $address->status,
                'confirmations_required' => max(1, (int) config('bitcoin.deposit_confirmations', 1)),
            ]]);
        } catch (Throwable $e) {
            Log::warning('User API could not generate a Bitcoin receiving address.', ['user_id' => $request->user()->getKey(), 'exception' => $e::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'receiving_address_unavailable', 'message' => 'A receiving address is temporarily unavailable.']], 503);
        }
    }

    public function transactions(Request $request, BitcoinTransactionHistoryService $history): JsonResponse
    {
        $perPage = min(50, max(1, (int) $request->query('per_page', 20)));
        $paginator = $history->paginate(
            $request->user(),
            config('bitcoin.network', 'testnet4'),
            $request->only(['type', 'status', 'search']),
            $perPage
        );
        return response()->json(['success' => true, 'data' => $paginator]);
    }
}
