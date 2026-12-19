<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Contracts\Nodes\LightningNode;
use Illuminate\Http\JsonResponse;
use Throwable;

class LightningOperationsController extends Controller
{
    public function show(LightningNode $lightning): JsonResponse
    {
        if (! (bool) config('bitcoin.lightning.enabled', false)) {
            return response()->json(['success' => true, 'data' => [
                'status' => 'not_configured', 'enabled' => false,
            ]]);
        }

        try {
            $info = $lightning->getInfo();
            $walletBalance = $lightning->getWalletBalance();
            $channelBalance = $lightning->getChannelBalance();
            $channels = $lightning->listChannels();
            $pending = $lightning->getPendingChannels();

            if (! array_key_exists('confirmed_balance', $walletBalance)
                || ! array_key_exists('unconfirmed_balance', $walletBalance)
                || ! array_key_exists('balance', $channelBalance)
                || ! array_key_exists('pending_open_balance', $channelBalance)
                || ! is_array($channels['channels'] ?? null)
                || ! is_array($pending['pending_open_channels'] ?? null)) {
                throw new \RuntimeException('LND returned an incomplete operations snapshot.');
            }

            $channelRows = $channels['channels'];
            $pendingChannels = $pending['pending_open_channels'];
            $activeChannels = count(array_filter($channelRows, fn ($channel) => (bool) ($channel['active'] ?? false)));
            $chains = is_array($info['chains'] ?? null) ? $info['chains'] : [];
            $bitcoinNetwork = null;
            foreach ($chains as $chain) {
                if (is_array($chain) && strtolower((string) ($chain['chain'] ?? '')) === 'bitcoin') {
                    $bitcoinNetwork = strtolower((string) ($chain['network'] ?? ''));
                    break;
                }
            }
            if ($bitcoinNetwork === null) {
                throw new \RuntimeException('LND did not report a Bitcoin network.');
            }

            return response()->json(['success' => true, 'data' => [
                'status' => ! empty($info['synced_to_chain']) ? 'online' : 'syncing',
                'enabled' => true,
                'identity_pubkey' => $info['identity_pubkey'] ?? null,
                'alias' => $info['alias'] ?? null,
                'network' => $bitcoinNetwork,
                'configured_network' => config('bitcoin.lightning.network'),
                'network_matches' => $bitcoinNetwork !== null && $bitcoinNetwork === strtolower((string) config('bitcoin.lightning.network', '')),
                'synced_to_chain' => (bool) ($info['synced_to_chain'] ?? false),
                'synced_to_graph' => (bool) ($info['synced_to_graph'] ?? false),
                'block_height' => isset($info['block_height']) ? (int) $info['block_height'] : null,
                'channel_count' => count($channelRows),
                'active_channel_count' => $activeChannels,
                'pending_channel_count' => count($pendingChannels),
                'wallet_balance' => [
                    'confirmed_balance_sat' => (int) $walletBalance['confirmed_balance'],
                    'unconfirmed_balance_sat' => (int) $walletBalance['unconfirmed_balance'],
                ],
                'channel_balance' => [
                    'balance_sat' => (int) $channelBalance['balance'],
                    'pending_open_sat' => (int) $channelBalance['pending_open_balance'],
                ],
                'channels' => array_map(fn ($channel) => [
                    'channel_point' => $channel['channel_point'] ?? null,
                    'remote_pubkey' => $channel['remote_pubkey'] ?? null,
                    'capacity_sat' => isset($channel['capacity']) ? (int) $channel['capacity'] : null,
                    'local_balance_sat' => isset($channel['local_balance']) ? (int) $channel['local_balance'] : null,
                    'remote_balance_sat' => isset($channel['remote_balance']) ? (int) $channel['remote_balance'] : null,
                    'active' => array_key_exists('active', $channel) ? (bool) $channel['active'] : null,
                    'private' => array_key_exists('private', $channel) ? (bool) $channel['private'] : null,
                ], $channelRows),
                'safety' => ['read_only' => true, 'payments_submitted' => false, 'channels_modified' => false, 'macaroon_exposed' => false],
            ]]);
        } catch (Throwable) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'lightning_node_unavailable',
                'message' => 'Lightning node diagnostics failed. Check the local LND service and AFRIK logs.',
            ]], 503);
        }
    }
}
