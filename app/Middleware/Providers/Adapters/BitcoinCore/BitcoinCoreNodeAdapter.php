<?php

namespace App\Middleware\Providers\Adapters\BitcoinCore;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Services\Bitcoin\BitcoinRpcClient;

/** Explicit Middleware adapter for the configured Bitcoin Core RPC node. */
class BitcoinCoreNodeAdapter implements BitcoinNode
{
    public function __construct(private readonly BitcoinRpcClient $rpc)
    {
    }

    /** Run an operation against one explicit, server-selected Bitcoin profile. */
    public function withNetwork(string $network, callable $callback): mixed
    {
        return $this->rpc->withNetwork($network, $callback);
    }

    public function call(string $method, array $params = [], bool $useWallet = false): mixed
    {
        // Preserve the legacy two-argument call shape when the default
        // non-wallet endpoint is used. Existing RPC clients and test doubles
        // rely on this backwards-compatible invocation.
        if ($useWallet) {
            return $this->rpc->call($method, $params, true);
        }

        return $this->rpc->call($method, $params);
    }

    public function callForWallet(string $walletName, string $method, array $params = []): mixed
    {
        return $this->rpc->callForWallet($walletName, $method, $params);
    }

    public function getBlockchainInfo(): array
    {
        return $this->rpc->getBlockchainInfo();
    }

    public function getWalletInfo(): array
    {
        return $this->rpc->getWalletInfo();
    }

    public function getNetworkInfo(): array
    {
        return $this->rpc->getNetworkInfo();
    }
}
