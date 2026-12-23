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
        // Customer and platform operations are always Mainnet. Testnet4 is
        // selected only inside a developer sandbox request with a bound key.
        $profile = (array) config('bitcoin.networks.main', []);
        $configured = (bool) ($profile['enabled'] ?? false)
            && trim((string) ($profile['url'] ?? '')) !== ''
            && trim((string) ($profile['username'] ?? '')) !== ''
            && trim((string) ($profile['password'] ?? '')) !== '';

        if (! (bool) ($profile['enabled'] ?? false)) {
            return response()->json(['success' => true, 'data' => [
                'status' => 'not_configured',
                'enabled' => false,
                'network' => 'main',
                'configured_network' => 'main',
                'last_checked_at' => now()->toISOString(),
            ]]);
        }

        if (! $configured) {
            return response()->json(['success' => false, 'data' => [
                'status' => 'misconfigured',
                'enabled' => true,
                'network' => null,
                'configured_network' => 'main',
                'last_checked_at' => now()->toISOString(),
                'message' => 'Mainnet Bitcoin RPC is enabled but its endpoint or credentials are incomplete.',
            ]], 503);
        }

        try {
            $readSnapshot = function () use ($bitcoin): array {
                $chain = $bitcoin->getBlockchainInfo();
                $actualNetwork = strtolower((string) ($chain['chain'] ?? ''));
                $networkMatches = $actualNetwork === 'main';

                if (! $networkMatches) {
                    return [
                        'chain' => $chain,
                        'network_info' => [],
                        'wallet' => null,
                        'wallet_status' => 'not_checked',
                    ];
                }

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
                    // Chain diagnostics remain useful when the configured wallet is unavailable.
                }

                return [
                    'chain' => $chain,
                    'network_info' => $network,
                    'wallet' => $wallet,
                    'wallet_status' => $walletStatus,
                ];
            };

            $snapshot = method_exists($bitcoin, 'withNetwork')
                ? $bitcoin->withNetwork('main', $readSnapshot)
                : $readSnapshot();

            $chain = $snapshot['chain'];
            $networkInfo = $snapshot['network_info'];
            $actualNetwork = strtolower((string) ($chain['chain'] ?? ''));
            $networkMatches = $actualNetwork === 'main';

            return response()->json(['success' => true, 'data' => [
                'status' => ! $networkMatches
                    ? 'network_mismatch'
                    : (empty($chain['initialblockdownload']) ? 'online' : 'syncing'),
                'enabled' => true,
                'network' => $actualNetwork !== '' ? $actualNetwork : null,
                'configured_network' => 'main',
                'network_matches' => $networkMatches,
                'block_height' => isset($chain['blocks']) ? (int) $chain['blocks'] : null,
                'header_height' => isset($chain['headers']) ? (int) $chain['headers'] : null,
                'verification_progress' => isset($chain['verificationprogress']) ? (float) $chain['verificationprogress'] : null,
                'initial_block_download' => (bool) ($chain['initialblockdownload'] ?? false),
                'chain_warning' => $chain['warnings'] ?? null,
                'node' => [
                    'version' => $networkInfo['version'] ?? null,
                    'subversion' => $networkInfo['subversion'] ?? null,
                    'connections' => isset($networkInfo['connections']) ? (int) $networkInfo['connections'] : null,
                    'relay_fee_btc_kvb' => $networkInfo['relayfee'] ?? null,
                ],
                'wallet_status' => $snapshot['wallet_status'],
                'wallet' => $snapshot['wallet'],
                'last_checked_at' => now()->toISOString(),
                'safety' => ['read_only' => true, 'transaction_broadcast' => false, 'private_keys_exposed' => false],
            ]]);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'bitcoin_node_unavailable',
                'message' => 'Bitcoin Mainnet diagnostics failed. Check the local Mainnet service, RPC credentials and AFRIK logs.',
            ], 'data' => [
                'status' => 'unavailable',
                'enabled' => true,
                'configured_network' => 'main',
                'last_checked_at' => now()->toISOString(),
            ]], 503);
        }
    }
}
