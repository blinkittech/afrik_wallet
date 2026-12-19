<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Http\JsonResponse;
use Throwable;

class BitcoinOperationsController extends Controller
{
    public function show(BitcoinNode $bitcoin): JsonResponse
    {
        if (! (bool) config('bitcoin.enabled', false)) {
            return response()->json(['success' => true, 'data' => [
                'status' => 'not_configured', 'enabled' => false,
            ]]);
        }

        try {
            $chain = $bitcoin->getBlockchainInfo();
            $network = $bitcoin->getNetworkInfo();
            $wallet = null;
            $walletStatus = 'unavailable';
            try {
                $rawWallet = $bitcoin->getWalletInfo();
                $wallet = [
                    'balance_btc' => isset($rawWallet['balance']) ? number_format((float) $rawWallet['balance'], 8, '.', '') : null,
                    'unconfirmed_balance_btc' => isset($rawWallet['unconfirmed_balance']) ? number_format((float) $rawWallet['unconfirmed_balance'], 8, '.', '') : null,
                    'immature_balance_btc' => isset($rawWallet['immature_balance']) ? number_format((float) $rawWallet['immature_balance'], 8, '.', '') : null,
                    'transaction_count' => isset($rawWallet['txcount']) ? (int) $rawWallet['txcount'] : null,
                    'keypool_size' => isset($rawWallet['keypoolsize']) ? (int) $rawWallet['keypoolsize'] : null,
                ];
                $walletStatus = 'available';
            } catch (Throwable) {
                // Node-level chain diagnostics remain useful when the wallet RPC is unavailable.
            }

            return response()->json(['success' => true, 'data' => [
                'status' => empty($chain['initialblockdownload']) ? 'online' : 'syncing',
                'enabled' => true,
                'network' => $chain['chain'] ?? null,
                'configured_network' => config('bitcoin.network'),
                'network_matches' => strtolower((string) ($chain['chain'] ?? '')) === strtolower((string) config('bitcoin.network', '')),
                'block_height' => isset($chain['blocks']) ? (int) $chain['blocks'] : null,
                'header_height' => isset($chain['headers']) ? (int) $chain['headers'] : null,
                'verification_progress' => isset($chain['verificationprogress']) ? (float) $chain['verificationprogress'] : null,
                'initial_block_download' => (bool) ($chain['initialblockdownload'] ?? false),
                'chain_warning' => $chain['warnings'] ?? null,
                'node' => [
                    'version' => $network['version'] ?? null,
                    'subversion' => $network['subversion'] ?? null,
                    'connections' => isset($network['connections']) ? (int) $network['connections'] : null,
                    'relay_fee_btc_kvb' => $network['relayfee'] ?? null,
                ],
                'wallet_status' => $walletStatus,
                'wallet' => $wallet,
                'safety' => ['read_only' => true, 'transaction_broadcast' => false, 'private_keys_exposed' => false],
            ]]);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'bitcoin_node_unavailable',
                'message' => 'Bitcoin node diagnostics failed. Check the local node service and AFRIK logs.',
            ]], 503);
        }
    }
}
