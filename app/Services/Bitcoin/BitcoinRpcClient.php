<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class BitcoinRpcClient implements BitcoinNode
{
    private ?string $forcedNetwork = null;

    /** Run background work against one explicitly selected, verified network. */
    public function withNetwork(string $network, callable $callback): mixed
    {
        if (! in_array($network, ['testnet4', 'main'], true)) {
            throw new RuntimeException('Unsupported Bitcoin RPC network selection.');
        }

        $previous = $this->forcedNetwork;
        $this->forcedNetwork = $network;
        try {
            return $callback();
        } finally {
            $this->forcedNetwork = $previous;
        }
    }

    /**
     * Execute a Bitcoin Core RPC method.
     *
     * @param array $params
     * @param bool $useWallet
     * @return mixed
     */
    public function call(
        string $method,
        array $params = [],
        bool $useWallet = false
    ): mixed {
        $profile = $this->developerNetworkProfile();
        $walletName = $useWallet
            ? (string) ($profile['wallet'] ?? config('bitcoin.wallet'))
            : null;

        if ($useWallet && $walletName === '') {
            throw new RuntimeException('Bitcoin RPC wallet is not configured.');
        }

        return $this->perform($method, $params, $walletName, $profile);
    }

    /**
     * Execute an RPC against a specific loaded Bitcoin Core wallet.
     * Wallet names are selected by trusted server-side records only.
     */
    public function callForWallet(
        string $walletName,
        string $method,
        array $params = []
    ): mixed {
        $walletName = trim($walletName);

        if (
            $walletName === ''
            || strlen($walletName) > 128
            || ! preg_match('/^[A-Za-z0-9._-]+$/', $walletName)
        ) {
            throw new RuntimeException('The requested Bitcoin Core wallet name is invalid.');
        }

        return $this->perform($method, $params, $walletName, $this->developerNetworkProfile());
    }

    private function perform(
        string $method,
        array $params,
        ?string $walletName,
        ?array $profile = null
    ): mixed {
        if ($profile !== null) {
            if (! (bool) ($profile['enabled'] ?? false)) {
                throw new RuntimeException('The Bitcoin network assigned to this developer API key is disabled.');
            }
            if (empty($profile['username']) || empty($profile['password']) || empty($profile['url'])) {
                throw new RuntimeException('The Bitcoin RPC profile assigned to this developer API key is incomplete.');
            }
            $this->assertDeveloperRpcChain($profile);
            return $this->sendRpc($profile, $method, $params, $walletName);
        }

        if (!config('bitcoin.enabled')) {
            throw new RuntimeException('Bitcoin RPC integration is disabled.');
        }

        $legacyProfile = [
            'url' => config('bitcoin.url'),
            'username' => config('bitcoin.username'),
            'password' => config('bitcoin.password'),
            'timeout' => (int) config('bitcoin.timeout'),
        ];

        if (empty($legacyProfile['url']) || empty($legacyProfile['username'])
            || empty($legacyProfile['password']) || $legacyProfile['timeout'] < 1) {
            throw new RuntimeException('Mainnet Bitcoin RPC environment configuration is incomplete.');
        }

        return $this->sendRpc($legacyProfile, $method, $params, $walletName);
    }

    private function developerNetworkProfile(): ?array
    {
        $request = app(\Illuminate\Http\Request::class);
        $apiKey = $request->attributes->get('developer_api_key');
        $network = $this->forcedNetwork ?? ($apiKey ? (string) $apiKey->network : null);
        if ($network === null) {
            return null;
        }
        if (! in_array($network, ['testnet4', 'main'], true)) {
            throw new RuntimeException('Developer API key has an unsupported Bitcoin network binding.');
        }

        $profile = config('bitcoin.networks.' . $network);
        if (! is_array($profile)) {
            throw new RuntimeException('The Bitcoin RPC profile for this developer key is unavailable.');
        }

        return $profile + ['expected_chain' => $network];
    }

    private function assertDeveloperRpcChain(array $profile): void
    {
        $request = app(\Illuminate\Http\Request::class);
        $expected = (string) ($profile['expected_chain'] ?? '');
        $verified = (array) $request->attributes->get('afrik_verified_bitcoin_networks', []);
        if ($expected !== '' && ($verified[$expected] ?? false) === true) {
            return;
        }

        $info = $this->sendRpc($profile, 'getblockchaininfo', [], null);
        if (! is_array($info) || ($info['chain'] ?? null) !== $expected) {
            throw new RuntimeException('Bitcoin Core chain mismatch. The developer API request was blocked.');
        }

        $verified[$expected] = true;
        $request->attributes->set('afrik_verified_bitcoin_networks', $verified);
    }

    private function sendRpc(array $profile, string $method, array $params, ?string $walletName): mixed
    {
        $baseUrl = rtrim((string) ($profile['url'] ?? ''), '/');
        $username = $profile['username'] ?? null;
        $password = $profile['password'] ?? null;
        if ($baseUrl === '' || empty($username) || empty($password)) {
            throw new RuntimeException('Bitcoin RPC credentials are not configured.');
        }

        $url = $baseUrl . '/';
        if ($walletName !== null) {
            $url .= 'wallet/' . rawurlencode($walletName);
        }

        $response = Http::timeout((int) ($profile['timeout'] ?? 20))
            ->withBasicAuth((string) $username, (string) $password)
            ->acceptJson()->asJson()->post($url, [
                'jsonrpc' => '1.0',
                'id' => 'afrik-' . bin2hex(random_bytes(8)),
                'method' => $method,
                'params' => $params,
            ]);

        $payload = $response->json();
        if (! is_array($payload)) {
            $this->validateHttpResponse($response);
            throw new RuntimeException('Bitcoin Core returned an invalid JSON response.');
        }
        if (array_key_exists('error', $payload) && ! empty($payload['error'])) {
            $error = $payload['error'];
            $code = $error['code'] ?? 'unknown';
            $message = $error['message'] ?? 'Unknown Bitcoin RPC error';
            throw new RuntimeException("Bitcoin RPC error ({$code}): {$message}");
        }
        $this->validateHttpResponse($response);
        if (! array_key_exists('result', $payload)) {
            throw new RuntimeException('Bitcoin RPC response does not contain a result.');
        }
        return $payload['result'];
    }

    /**
     * Retrieve blockchain information.
     */
    public function getBlockchainInfo(): array
    {
        return $this->call('getblockchaininfo');
    }

    /**
     * Retrieve wallet information.
     */
    public function getWalletInfo(): array
    {
        return $this->call(
            'getwalletinfo',
            [],
            true
        );
    }

    /**
     * Retrieve network information.
     */
    public function getNetworkInfo(): array
    {
        return $this->call('getnetworkinfo');
    }

    /**
     * Validate the HTTP response.
     */
    private function validateHttpResponse(Response $response): void
    {
        if ($response->status() === 401) {
            throw new RuntimeException(
                'Bitcoin RPC authentication failed. Check RPC credentials.'
            );
        }

        if ($response->status() === 403) {
            throw new RuntimeException(
                'Bitcoin RPC access forbidden. Check RPC access configuration.'
            );
        }

        if (!$response->successful()) {
            throw new RuntimeException(
                'Bitcoin RPC HTTP request failed with status '
                . $response->status()
                . '.'
            );
        }
    }
}
