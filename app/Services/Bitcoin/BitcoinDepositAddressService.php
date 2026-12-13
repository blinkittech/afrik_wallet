<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BitcoinDepositAddressService
{
    public function __construct(
        private readonly BitcoinNode $bitcoin,
        private readonly ActivityLogger $activityLogger
    ) {}

    public function getOrCreateAddress(User $user): WalletAddress
    {
        return DB::transaction(function () use ($user) {
            // Serialize address requests for this user.
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $network = config('bitcoin.network');
            $asset = 'BTC';

            if (!in_array($network, ['testnet4', 'main'], true)) {
                throw new RuntimeException(
                    'Unsupported Bitcoin network configuration.'
                );
            }

            if (
                !$lockedUser->hasCompletedProfile()
                || !$lockedUser->hasTwoFactorEnabled()
            ) {
                throw new RuntimeException(
                    'Your profile and two-factor authentication must be completed.'
                );
            }

            // Confirm that Bitcoin Core is connected to the expected network.
            $blockchain = $this->bitcoin->getBlockchainInfo();

            if (($blockchain['chain'] ?? null) !== $network) {
                throw new RuntimeException(
                    'Bitcoin network mismatch. Address generation stopped.'
                );
            }

            // Find or create the user's BTC wallet.
            $wallet = Wallet::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('asset', $asset)
                ->where('network', $network)
                ->lockForUpdate()
                ->first();

            if (!$wallet) {
                $wallet = Wallet::create([
                    'user_id' => $lockedUser->getKey(),
                    'asset' => $asset,
                    'network' => $network,
                    'status' => 'active',
                ]);

                $this->activityLogger->log(
                    'wallet.created',
                    $lockedUser,
                    'Bitcoin wallet created.',
                    [
                        'wallet_id' => $wallet->id,
                        'asset' => $asset,
                        'network' => $network,
                    ]
                );
            }

            if ($wallet->status !== 'active') {
                throw new RuntimeException(
                    'This Bitcoin wallet is currently unavailable.'
                );
            }

            // Reuse the current address until a deposit is detected.
            $existingAddress = $wallet->addresses()
                ->where('status', 'active')
                ->latest('id')
                ->first();

            if ($existingAddress) {
                $this->activityLogger->log(
                    'bitcoin.deposit_address.reused',
                    $lockedUser,
                    'Existing Bitcoin deposit address retrieved.',
                    [
                        'wallet_id' => $wallet->id,
                        'wallet_address_id' => $existingAddress->id,
                        'network' => $network,
                    ]
                );

                return $existingAddress;
            }

            $label = 'afrik-user-' . $lockedUser->getKey();

            // Generate a native SegWit deposit address.
            $address = $this->bitcoin->call(
                'getnewaddress',
                [$label, 'bech32'],
                true
            );

            if (!is_string($address) || $address === '') {
                throw new RuntimeException(
                    'Bitcoin Core did not return a deposit address.'
                );
            }

            // Verify that the address belongs to our configured wallet.
            $addressInfo = $this->bitcoin->call(
                'getaddressinfo',
                [$address],
                true
            );

            if (
                empty($addressInfo['ismine'])
                || ($addressInfo['address'] ?? null) !== $address
            ) {
                throw new RuntimeException(
                    'Generated address failed wallet ownership verification.'
                );
            }

            $walletAddress = $wallet->addresses()->create([
                'address' => $address,
                'network' => $network,
                'address_type' => 'bech32',
                'label' => $label,
                'script_pub_key' => $addressInfo['scriptPubKey'] ?? null,
                'status' => 'active',
                'is_used' => false,
            ]);

            $this->activityLogger->log(
                'bitcoin.deposit_address.generated',
                $lockedUser,
                'New Bitcoin deposit address generated.',
                [
                    'wallet_id' => $wallet->id,
                    'wallet_address_id' => $walletAddress->id,
                    'network' => $network,
                    'address_type' => 'bech32',
                ]
            );

            return $walletAddress;
        }, 3);
    }

    public function regenerateAddress(User $user): WalletAddress
    {
        return DB::transaction(function () use ($user) {

            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                !$lockedUser->hasCompletedProfile()
                || !$lockedUser->hasTwoFactorEnabled()
            ) {
                throw new RuntimeException(
                    'Your profile and two-factor authentication must be completed.'
                );
            }

            $network = config('bitcoin.network');

            if (!in_array($network, ['testnet4', 'main'], true)) {
                throw new RuntimeException(
                    'Unsupported Bitcoin network configuration.'
                );
            }

            $blockchain = $this->bitcoin->getBlockchainInfo();

            if (($blockchain['chain'] ?? null) !== $network) {
                throw new RuntimeException(
                    'Bitcoin network mismatch. Address regeneration stopped.'
                );
            }

            $wallet = Wallet::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('asset', 'BTC')
                ->where('network', $network)
                ->lockForUpdate()
                ->firstOrFail();

            if ($wallet->status !== 'active') {
                throw new RuntimeException(
                    'This Bitcoin wallet is currently unavailable.'
                );
            }

            // Preserve all previous addresses and their transaction history.
            $wallet->addresses()
                ->where('status', 'active')
                ->update([
                    'status' => 'inactive',
                ]);

            $label = 'afrik-user-' . $lockedUser->getKey();

            $address = $this->bitcoin->call(
                'getnewaddress',
                [$label, 'bech32'],
                true
            );

            if (!is_string($address) || $address === '') {
                throw new RuntimeException(
                    'Bitcoin Core did not return a deposit address.'
                );
            }

            $addressInfo = $this->bitcoin->call(
                'getaddressinfo',
                [$address],
                true
            );

            if (
                empty($addressInfo['ismine'])
                || ($addressInfo['address'] ?? null) !== $address
            ) {
                throw new RuntimeException(
                    'Generated address failed wallet ownership verification.'
                );
            }

            $walletAddress = $wallet->addresses()->create([
                'address' => $address,
                'network' => $network,
                'address_type' => 'bech32',
                'label' => $label,
                'script_pub_key' => $addressInfo['scriptPubKey'] ?? null,
                'status' => 'active',
                'is_used' => false,
            ]);

            $this->activityLogger->log(
                'bitcoin.deposit_address.regenerated',
                $lockedUser,
                'User regenerated their Bitcoin deposit address.',
                [
                    'wallet_id' => $wallet->id,
                    'new_wallet_address_id' => $walletAddress->id,
                    'network' => $network,
                ]
            );

            return $walletAddress;

        }, 3);
    }
}
