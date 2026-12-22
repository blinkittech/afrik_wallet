<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class WalletController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $apiKey = $request->attributes->get('developer_api_key');
        $network = $apiKey->network;

        $wallet = Wallet::query()
            ->where('user_id', $user->getKey())
            ->where('asset', 'BTC')
            ->where('network', $network)
            ->first();

        if (!$wallet) {
            return response()->json([
                'success' => true,
                'data' => [
                    'wallet' => null,
                    'message' => 'No Bitcoin wallet has been created for this account yet.',
                ],
            ]);
        }

        $address = $wallet->activeAddress()->where('developer_app_id', $apiKey->developer_app_id)->latest('id')->first();

        return response()->json([
            'success' => true,
            'data' => [
                'wallet' => [
                    'id' => $wallet->id,
                    'asset' => $wallet->asset,
                    'network' => $wallet->network,
                    'status' => $wallet->status,
                    'receiving_address' => $address?->address,
                    'created_at' => $wallet->created_at?->toISOString(),
                ],
            ],
        ]);
    }

    public function balance(
        Request $request,
        BitcoinBalanceService $balanceService
    ): JsonResponse {
        $user = $request->user();
        $network = $request->attributes->get('developer_api_key')->network;

        return response()->json([
            'success' => true,
            'data' => $balanceService->getSummary($user, $network),
        ]);
    }

    public function receiveAddress(
        Request $request,
        BitcoinDepositAddressService $addressService
    ): JsonResponse {
        $user = $request->user();

        try {
            $apiKey = $request->attributes->get('developer_api_key');
            $address = $addressService->getOrCreateAddress(
                $user,
                $apiKey?->developer_app_id,
                $apiKey?->network
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'address' => $address->address,
                    'network' => $address->network,
                    'address_type' => $address->address_type,
                    'status' => $address->status,
                    'created_at' => $address->created_at?->toISOString(),
                    'confirmations_required' => max(
                        1,
                        (int) config('bitcoin.deposit_confirmations', 1)
                    ),
                ],
            ], 200);
        } catch (Throwable $exception) {
            Log::warning('Developer API could not retrieve a Bitcoin receiving address.', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'receiving_address_unavailable',
                    'message' => 'A receiving address is temporarily unavailable. Please retry shortly.',
                ],
            ], 503);
        }
    }
}
