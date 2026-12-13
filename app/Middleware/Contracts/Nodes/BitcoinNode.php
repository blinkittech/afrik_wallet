<?php

namespace App\Middleware\Contracts\Nodes;

/** Middleware-owned contract for the configured Bitcoin Core node. */
interface BitcoinNode
{
    public function call(string $method, array $params = [], bool $useWallet = false): mixed;

    public function getBlockchainInfo(): array;

    public function getWalletInfo(): array;

    public function getNetworkInfo(): array;
}
