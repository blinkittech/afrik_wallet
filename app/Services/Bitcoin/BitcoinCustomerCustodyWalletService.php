<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\Wallet;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class BitcoinCustomerCustodyWalletService
{
    public function __construct(private readonly BitcoinNode $bitcoin)
    {
    }

    public function ensureProvisioned(Wallet $wallet): Wallet
    {
        if (! (bool) config('bitcoin.customer_wallets.enabled', false)) {
            throw new RuntimeException('Customer-specific Bitcoin custody wallets are not enabled.');
        }

        $masterKey = $this->masterKey();
        $network = (string) $wallet->network;
        $expectedChain = $network === 'main' ? 'main' : ($network === 'testnet4' ? 'test' : null);

        if ($expectedChain === null) {
            throw new RuntimeException('Customer-specific Bitcoin custody does not support this network.');
        }

        $chain = $this->bitcoin->getBlockchainInfo()['chain'] ?? null;
        if ($chain !== $expectedChain) {
            throw new RuntimeException('Bitcoin Core network does not match the customer wallet network.');
        }

        if (! method_exists($this->bitcoin, 'callForWallet')) {
            throw new RuntimeException('The configured Bitcoin node adapter does not support wallet-scoped RPC.');
        }

        $walletName = $wallet->custody_wallet_name ?: $this->walletName((string) $wallet->user_id, $network);
        $lockName = 'bitcoin:customer-custody:provision:'.hash('sha256', $walletName);

        return Cache::store('database')->lock($lockName, 120)->block(15, function () use ($wallet, $walletName, $masterKey, $network): Wallet {
            $wallet->refresh();

            if (
                $wallet->custody_wallet_status === 'ready'
                && $wallet->custody_wallet_name === $walletName
                && $wallet->account_xpub
                && $wallet->receive_descriptor
                && $wallet->change_descriptor
            ) {
                $this->assertExistingCoreWalletAvailable($walletName);
                return $wallet;
            }

            $wallet->forceFill([
                'custody_wallet_name' => $walletName,
                'custody_wallet_status' => 'provisioning',
            ])->save();

            $passphrase = $this->walletPassphrase($walletName, $masterKey);
            $this->ensureCoreWalletExists($walletName, $passphrase);

            $walletInfo = $this->callForWallet($walletName, 'getwalletinfo');
            if (
                ! is_array($walletInfo)
                || ($walletInfo['descriptors'] ?? false) !== true
                || ($walletInfo['private_keys_enabled'] ?? false) !== true
                || ! array_key_exists('unlocked_until', $walletInfo)
            ) {
                throw new RuntimeException('The customer custody wallet is not an encrypted descriptor wallet.');
            }

            $descriptorResponse = $this->callForWallet($walletName, 'listdescriptors', [false]);
            $descriptors = is_array($descriptorResponse['descriptors'] ?? null)
                ? $descriptorResponse['descriptors']
                : [];

            $coinType = $network === 'main' ? '0' : '1';
            $receive = null;
            $change = null;
            $xpub = null;

            foreach ($descriptors as $entry) {
                if (! is_array($entry) || ! is_string($entry['desc'] ?? null)) {
                    continue;
                }

                $descriptor = $entry['desc'];
                if (preg_match('/(?:xprv|tprv)/', $descriptor)) {
                    throw new RuntimeException('Bitcoin Core returned private descriptor material when public descriptors were requested.');
                }

                if (! preg_match(
                    '/\[[0-9a-fA-F]{8}\/84h\/'.$coinType.'h\/0h\]((?:xpub|tpub)[1-9A-HJ-NP-Za-km-z]{80,120})/',
                    $descriptor,
                    $matches
                )) {
                    continue;
                }

                $descriptorXpub = $matches[1];
                $isInternal = (bool) ($entry['internal'] ?? false);
                $isActive = (bool) ($entry['active'] ?? false);

                if (! $isActive) {
                    continue;
                }

                if ($isInternal && str_contains($descriptor, '/1/*')) {
                    $change = $descriptor;
                } elseif (! $isInternal && str_contains($descriptor, '/0/*')) {
                    $receive = $descriptor;
                }

                if ($xpub === null) {
                    $xpub = $descriptorXpub;
                } elseif (! hash_equals($xpub, $descriptorXpub)) {
                    throw new RuntimeException('The customer custody wallet descriptors do not share one account xpub.');
                }
            }

            $expectedPrefix = $network === 'main' ? 'xpub' : 'tpub';
            if (
                ! is_string($xpub)
                || ! str_starts_with($xpub, $expectedPrefix)
                || ! is_string($receive)
                || ! is_string($change)
            ) {
                throw new RuntimeException('Bitcoin Core did not return a valid BIP84 customer account xpub and receive/change descriptors.');
            }

            $wallet->forceFill([
                'custody_wallet_name' => $walletName,
                'account_xpub' => $xpub,
                'receive_descriptor' => $receive,
                'change_descriptor' => $change,
                'custody_wallet_status' => 'ready',
                'custody_wallet_provisioned_at' => now(),
            ])->save();

            return $wallet->fresh();
        });
    }

    /**
     * Unlock one customer wallet only for the duration of a server-side
     * operation. The derived passphrase is never persisted or returned.
     */
    public function withWalletUnlocked(string $walletName, callable $callback): mixed
    {
        $masterKey = $this->masterKey();
        if (! method_exists($this->bitcoin, 'callForWallet')) {
            throw new RuntimeException('The configured Bitcoin node adapter does not support wallet-scoped RPC.');
        }

        $lockName = 'bitcoin:customer-custody:unlock:'.hash('sha256', $walletName);

        return Cache::store('database')->lock($lockName, 120)->block(15, function () use ($walletName, $masterKey, $callback): mixed {
            $info = $this->callForWallet($walletName, 'getwalletinfo');
            if (! is_array($info) || ! array_key_exists('unlocked_until', $info)) {
                throw new RuntimeException('The customer Bitcoin Core wallet is not encrypted.');
            }

            $alreadyUnlocked = (int) $info['unlocked_until'] > time();
            if (! $alreadyUnlocked) {
                $this->callForWallet(
                    $walletName,
                    'walletpassphrase',
                    [$this->walletPassphrase($walletName, $masterKey), max(10, (int) config('bitcoin.customer_wallets.unlock_timeout', 60))]
                );
            }

            try {
                return $callback();
            } finally {
                // Always return the customer wallet to the locked state,
                // including when it was already unlocked before this request.
                try {
                    $this->callForWallet($walletName, 'walletlock');
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private function assertExistingCoreWalletAvailable(string $walletName): void
    {
        $loaded = $this->bitcoin->call('listwallets');
        if (is_array($loaded) && in_array($walletName, $loaded, true)) {
            return;
        }

        $directory = $this->bitcoin->call('listwalletdir');
        $known = collect($directory['wallets'] ?? [])
            ->pluck('name')
            ->filter(fn ($name) => is_string($name))
            ->contains($walletName);

        if (! $known) {
            throw new RuntimeException('The customer custody wallet is missing from Bitcoin Core storage. Automatic recreation is blocked to protect existing key material.');
        }

        $this->bitcoin->call('loadwallet', [$walletName]);
    }

    private function ensureCoreWalletExists(string $walletName, string $passphrase): void
    {
        $loaded = $this->bitcoin->call('listwallets');
        if (is_array($loaded) && in_array($walletName, $loaded, true)) {
            return;
        }

        $directory = $this->bitcoin->call('listwalletdir');
        $known = collect($directory['wallets'] ?? [])
            ->pluck('name')
            ->filter(fn ($name) => is_string($name))
            ->contains($walletName);

        if ($known) {
            $this->bitcoin->call('loadwallet', [$walletName]);
            return;
        }

        // Descriptors are enabled explicitly. Each customer's wallet has an
        // independent encrypted HD seed and never shares the platform seed.
        $this->bitcoin->call('createwallet', [
            $walletName,
            false,
            false,
            $passphrase,
            false,
            true,
        ]);
    }

    private function callForWallet(string $walletName, string $method, array $params = []): mixed
    {
        return $this->bitcoin->callForWallet($walletName, $method, $params);
    }

    private function walletName(string $userId, string $network): string
    {
        return 'afrik_customer_'.substr(hash('sha256', $network.'|'.$userId), 0, 32);
    }

    private function walletPassphrase(string $walletName, string $masterKey): string
    {
        return hash_hmac('sha256', 'bitcoin-core-wallet|'.$walletName, $masterKey);
    }

    private function masterKey(): string
    {
        $key = trim((string) config('bitcoin.customer_wallets.master_key', ''));

        if (! preg_match('/^[a-fA-F0-9]{64}$/', $key)) {
            throw new RuntimeException('BITCOIN_CUSTOMER_WALLET_MASTER_KEY must be a 64-character hexadecimal key generated with openssl rand -hex 32 before customer custody wallets can be enabled.');
        }

        return $key;
    }
}
