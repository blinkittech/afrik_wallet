<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinAddressGenerationAttempt;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BitcoinDepositAddressService
{
    public function __construct(
        private readonly BitcoinNode $bitcoin,
        private readonly ActivityLogger $activityLogger
    ) {}

    public function getOrCreateAddress(User $user, ?int $developerAppId = null, ?string $network = null): WalletAddress
    {
        return $this->resolveAddress($user, false, $developerAppId, $network);
    }

    public function regenerateAddress(User $user, ?int $developerAppId = null, ?string $network = null): WalletAddress
    {
        return $this->resolveAddress($user, true, $developerAppId, $network);
    }

    private function resolveAddress(User $user, bool $forceNew, ?int $developerAppId = null, ?string $network = null): WalletAddress
    {
        $network = $network ?? $this->configuredNetwork();
        if (! in_array($network, ['testnet4', 'main'], true)) {
            throw new RuntimeException('Unsupported Bitcoin network configuration.');
        }
        $this->assertUserCanReceive($user);
        $this->assertNodeNetwork($network);

        $prepared = DB::transaction(function () use ($user, $network, $forceNew, $developerAppId) {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertUserCanReceive($lockedUser);

            $wallet = Wallet::query()->firstOrCreate(
                [
                    'user_id' => $lockedUser->getKey(),
                    'asset' => 'BTC',
                    'network' => $network,
                ],
                ['status' => 'active']
            );
            $walletWasCreated = $wallet->wasRecentlyCreated;

            $wallet = Wallet::query()
                ->whereKey($wallet->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($wallet->status !== 'active') {
                throw new RuntimeException(
                    'This Bitcoin wallet is currently unavailable.'
                );
            }

            if (!$forceNew) {
                $availableQuery = $wallet->generalDepositAddresses()
                    ->where('developer_app_id', $developerAppId)
                    ->where('status', 'active')
                    ->where('is_used', false);

                if ((bool) config('bitcoin.customer_wallets.enabled', false)) {
                    $availableQuery->where('label', 'like', 'afrik-customer-custody-%');
                }

                $availableAddress = $availableQuery->latest('id')->first();

                if ($availableAddress) {
                    return [
                        'address' => $availableAddress,
                        'attempt_id' => null,
                        'wallet_created' => $walletWasCreated,
                        'user_id' => $lockedUser->getKey(),
                        'wallet_id' => $wallet->getKey(),
                    ];
                }
            }

            // Resume an interrupted request instead of generating another node address.
            $attempt = BitcoinAddressGenerationAttempt::query()
                ->where('wallet_id', $wallet->getKey())
                ->where('developer_app_id', $developerAppId)
                ->where('status', 'pending')
                ->oldest('id')
                ->lockForUpdate()
                ->first();

            if (!$attempt) {
                $attemptId = (string) Str::uuid();
                $label = (bool) config('bitcoin.customer_wallets.enabled', false)
                    ? sprintf(
                        'afrik-customer-custody-%s-app-%s-receive-%s',
                        substr(hash('sha256', (string) $lockedUser->getKey()), 0, 16),
                        $developerAppId ?? 'customer',
                        $attemptId
                    )
                    : sprintf(
                        'afrik-user-%s-app-%s-receive-%s',
                        $lockedUser->getKey(),
                        $developerAppId ?? 'customer',
                        $attemptId
                    );

                $attempt = BitcoinAddressGenerationAttempt::query()->create([
                    'wallet_id' => $wallet->getKey(),
                    'developer_app_id' => $developerAppId,
                    'user_id' => $lockedUser->getKey(),
                    'network' => $network,
                    'label' => $label,
                    'status' => 'pending',
                ]);
            }

            return [
                'address' => null,
                'attempt_id' => $attempt->getKey(),
                'wallet_created' => $walletWasCreated,
                'user_id' => $lockedUser->getKey(),
                'wallet_id' => $wallet->getKey(),
            ];
        });

        if (!empty($prepared['wallet_created'])) {
            $this->activityLogger->log(
                'wallet.created',
                User::query()->whereKey($prepared['user_id'])->first(),
                'Bitcoin wallet created.',
                [
                    'wallet_id' => $prepared['wallet_id'],
                    'asset' => 'BTC',
                    'network' => $network,
                ]
            );
        }

        if ((bool) config('bitcoin.customer_wallets.enabled', false)) {
            $wallet = Wallet::query()->whereKey($prepared['wallet_id'])->firstOrFail();
            app(BitcoinCustomerCustodyWalletService::class)->ensureProvisioned($wallet);
        }

        if ($prepared['address'] instanceof WalletAddress) {
            return $prepared['address'];
        }

        return $this->completeGenerationAttempt((int) $prepared['attempt_id']);
    }

    /**
     * Complete a durable address-generation attempt.
     *
     * The attempt is committed before calling Bitcoin Core. If the process
     * stops after getnewaddress succeeds, the next request recovers the same
     * address through the unique wallet label instead of creating another.
     */
    private function completeGenerationAttempt(int $attemptId): WalletAddress
    {
        $walletId = BitcoinAddressGenerationAttempt::query()
            ->whereKey($attemptId)
            ->value('wallet_id');
        $wallet = $walletId ? Wallet::query()->find($walletId) : null;

        if ($wallet?->custody_wallet_name) {
            return app(BitcoinCustomerCustodyWalletService::class)->withWalletUnlocked(
                $wallet->custody_wallet_name,
                fn (): WalletAddress => $this->completeGenerationAttemptUsingWallet(
                    $attemptId,
                    $wallet->custody_wallet_name
                )
            );
        }

        return $this->completeGenerationAttemptUsingWallet($attemptId, null);
    }

    private function completeGenerationAttemptUsingWallet(
        int $attemptId,
        ?string $walletName
    ): WalletAddress {
        try {
            $result = DB::transaction(function () use ($attemptId, $walletName) {
                $attempt = BitcoinAddressGenerationAttempt::query()
                    ->whereKey($attemptId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($attempt->status === 'recorded' && $attempt->address) {
                    return [
                        'wallet_address' => WalletAddress::query()
                            ->where('address', $attempt->address)
                            ->where('network', $attempt->network)
                            ->firstOrFail(),
                        'created' => false,
                    ];
                }

                if ($attempt->status !== 'pending') {
                    throw new RuntimeException(
                        'Bitcoin address generation attempt is not recoverable.'
                    );
                }

                $labels = $this->rpcCall($walletName, 'listlabels', []);

                if (!is_array($labels)) {
                    throw new RuntimeException(
                        'Bitcoin Core returned an invalid wallet label response.'
                    );
                }

                $address = null;

                if (in_array($attempt->label, $labels, true)) {
                    $labelledAddresses = $this->rpcCall(
                        $walletName,
                        'getaddressesbylabel',
                        [$attempt->label]
                    );

                    if (!is_array($labelledAddresses) || empty($labelledAddresses)) {
                        throw new RuntimeException(
                            'Bitcoin Core reports the generation label exists, but no address was returned. Manual reconciliation is required.'
                        );
                    }

                    if (count($labelledAddresses) !== 1) {
                        throw new RuntimeException(
                            'Multiple Bitcoin addresses exist under one generation label. Manual reconciliation is required.'
                        );
                    }

                    $address = array_key_first($labelledAddresses);
                } else {
                    $address = $this->rpcCall(
                        $walletName,
                        'getnewaddress',
                        [$attempt->label, 'bech32']
                    );
                }

                if (!is_string($address) || $address === '') {
                    throw new RuntimeException(
                        'Bitcoin Core did not return a deposit address.'
                    );
                }

                $addressInfo = $this->rpcCall(
                    $walletName,
                    'getaddressinfo',
                    [$address]
                );

                if (
                    !is_array($addressInfo)
                    || empty($addressInfo['ismine'])
                    || ($addressInfo['address'] ?? null) !== $address
                ) {
                    throw new RuntimeException(
                        'Generated address failed wallet ownership verification.'
                    );
                }

                $wallet = Wallet::query()
                    ->whereKey($attempt->wallet_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $walletAddress = WalletAddress::query()->firstOrCreate(
                    ['address' => $address],
                    [
                        'wallet_id' => $wallet->getKey(),
                        'developer_app_id' => $attempt->developer_app_id,
                        'network' => $attempt->network,
                        'address_type' => 'bech32',
                        'label' => $attempt->label,
                        'script_pub_key' => $addressInfo['scriptPubKey'] ?? null,
                        'status' => 'active',
                        'is_used' => false,
                    ]
                );

                if (
                    (int) $walletAddress->wallet_id !== (int) $wallet->getKey()
                    || $walletAddress->network !== $attempt->network
                    || (string) ($walletAddress->developer_app_id ?? '') !== (string) ($attempt->developer_app_id ?? '')
                ) {
                    throw new RuntimeException(
                        'Bitcoin Core returned an address already assigned to another wallet.'
                    );
                }

                // Keep the new address active before retiring older display addresses.
                $olderAddresses = $wallet->generalDepositAddresses()
                    ->where('developer_app_id', $attempt->developer_app_id)
                    ->where('id', '<>', $walletAddress->getKey())
                    ->where('status', 'active');

                if ((bool) config('bitcoin.customer_wallets.enabled', false)) {
                    // Keep legacy shared-wallet addresses active. The next
                    // scanner phase must continue monitoring them alongside
                    // the newly isolated customer descriptor wallet.
                    $olderAddresses->where('label', 'like', 'afrik-customer-custody-%');
                }

                $olderAddresses->update(['status' => 'inactive']);

                $attempt->update([
                    'address' => $address,
                    'status' => 'recorded',
                    'last_error' => null,
                    'completed_at' => now(),
                ]);

                return [
                    'wallet_address' => $walletAddress,
                    'created' => true,
                    'user_id' => $attempt->user_id,
                    'wallet_id' => $wallet->getKey(),
                    'network' => $attempt->network,
                ];
            }, 3);
        } catch (Throwable $exception) {
            // Keep the durable attempt pending so a later request can recover it.
            try {
                BitcoinAddressGenerationAttempt::query()
                    ->whereKey($attemptId)
                    ->where('status', 'pending')
                    ->update([
                        'last_error' => substr($exception->getMessage(), 0, 5000),
                        'updated_at' => now(),
                    ]);
            } catch (Throwable $diagnosticException) {
                report($diagnosticException);
            }

            throw $exception;
        }

        if (!empty($result['created'])) {
            $user = User::query()->whereKey($result['user_id'])->first();
            $this->activityLogger->log(
                'bitcoin.deposit_address.generated',
                $user,
                'New Bitcoin deposit address generated or recovered.',
                [
                    'wallet_id' => $result['wallet_id'],
                    'wallet_address_id' => $result['wallet_address']->getKey(),
                    'network' => $result['network'],
                    'address_type' => 'bech32',
                ]
            );
        }

        return $result['wallet_address'];
    }

    private function rpcCall(?string $walletName, string $method, array $params = []): mixed
    {
        if ($walletName !== null) {
            if (! method_exists($this->bitcoin, 'callForWallet')) {
                throw new RuntimeException('Wallet-scoped Bitcoin RPC is unavailable.');
            }

            return $this->bitcoin->callForWallet($walletName, $method, $params);
        }

        return $this->bitcoin->call($method, $params, true);
    }

    private function configuredNetwork(): string
    {
        $network = (string) config('bitcoin.network');

        if (!in_array($network, ['testnet4', 'main'], true)) {
            throw new RuntimeException(
                'Unsupported Bitcoin network configuration.'
            );
        }

        return $network;
    }

    private function assertNodeNetwork(string $network): void
    {
        $blockchain = $this->bitcoin->getBlockchainInfo();

        if (($blockchain['chain'] ?? null) !== $network) {
            throw new RuntimeException(
                'Bitcoin network mismatch. Address generation stopped.'
            );
        }
    }

    private function assertUserCanReceive(User $user): void
    {
        if (
            !$user->hasCompletedProfile()
            || !$user->hasTwoFactorEnabled()
        ) {
            throw new RuntimeException(
                'Your profile and two-factor authentication must be completed.'
            );
        }
    }
}
