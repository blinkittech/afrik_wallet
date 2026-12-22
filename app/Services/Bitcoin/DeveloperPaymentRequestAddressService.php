<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DeveloperPaymentRequestAddressService
{
    public function __construct(
        private readonly BitcoinNode $bitcoin,
        private readonly ActivityLogger $activityLogger
    ) {}

    public function createFor(
        User $user,
        string $network,
        string $requestReference,
        ?int $developerAppId = null
    ): WalletAddress {
        if (! in_array($network, ['testnet4', 'main'], true)) {
            throw new RuntimeException(
                'Unsupported Bitcoin payment request network.'
            );
        }

        $profile = (array) config('bitcoin.networks.' . $network, []);
        if (! (bool) ($profile['enabled'] ?? false)) {
            throw new RuntimeException('The requested developer Bitcoin network is not enabled.');
        }

        return DB::transaction(function () use (
            $user,
            $network,
            $requestReference,
            $developerAppId
        ) {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $blockchain = $this->bitcoin->getBlockchainInfo();

            if (($blockchain['chain'] ?? null) !== $network) {
                throw new RuntimeException(
                    'Bitcoin Core network does not match the payment request network.'
                );
            }

            $wallet = Wallet::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('asset', 'BTC')
                ->where('network', $network)
                ->lockForUpdate()
                ->first();

            if (! $wallet) {
                $wallet = Wallet::create([
                    'user_id' => $lockedUser->getKey(),
                    'asset' => 'BTC',
                    'network' => $network,
                    'status' => 'active',
                ]);

                $this->activityLogger->log(
                    'wallet.created',
                    $lockedUser,
                    'Bitcoin wallet created for developer payment requests.',
                    [
                        'wallet_id' => $wallet->id,
                        'asset' => 'BTC',
                        'network' => $network,
                    ]
                );
            }

            if ($wallet->status !== 'active') {
                throw new RuntimeException(
                    'The Bitcoin wallet is currently unavailable.'
                );
            }

            // Every payment request receives its own address.
            // Never reuse the user's general deposit address.
            $label = 'afrik-payment-' . $requestReference;

            $address = $this->bitcoin->call(
                'getnewaddress',
                [$label, 'bech32'],
                true
            );

            if (! is_string($address) || $address === '') {
                throw new RuntimeException(
                    'Bitcoin Core did not return a payment address.'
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
                    'Generated payment address failed wallet ownership verification.'
                );
            }

            $walletAddress = $wallet->addresses()->create([
                'address' => $address,
                'developer_app_id' => $developerAppId,
                'network' => $network,
                'address_type' => 'bech32',
                'label' => $label,
                'script_pub_key' => $addressInfo['scriptPubKey'] ?? null,
                'status' => 'active',
                'is_used' => false,
            ]);

            $this->activityLogger->log(
                'developer.payment_request.address_created',
                $lockedUser,
                'A unique Bitcoin receiving address was generated for a developer payment request.',
                [
                    'wallet_id' => $wallet->id,
                    'wallet_address_id' => $walletAddress->id,
                    'network' => $network,
                    'request_reference' => $requestReference,
                    'address_type' => 'bech32',
                ]
            );

            return $walletAddress;
        }, 3);
    }
}
