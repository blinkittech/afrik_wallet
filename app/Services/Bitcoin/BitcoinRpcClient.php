<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class BitcoinRpcClient implements BitcoinNode
{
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
        $walletName = $useWallet ? (string) config('bitcoin.wallet') : null;

        if ($useWallet && $walletName === '') {
            throw new RuntimeException('Bitcoin RPC wallet is not configured.');
        }

        return $this->perform($method, $params, $walletName);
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

        return $this->perform($method, $params, $walletName);
    }

    private function perform(
        string $method,
        array $params,
        ?string $walletName
    ): mixed {
        if (!config('bitcoin.enabled')) {
            throw new RuntimeException('Bitcoin RPC integration is disabled.');
        }

        $baseUrl = rtrim((string) config('bitcoin.url'), '/');
        $username = config('bitcoin.username');
        $password = config('bitcoin.password');

        if (empty($username) || empty($password)) {
            throw new RuntimeException('Bitcoin RPC credentials are not configured.');
        }

        $url = $baseUrl . '/';

        if ($walletName !== null) {
            $url .= 'wallet/' . rawurlencode($walletName);
        }

        $response = Http::timeout((int) config('bitcoin.timeout', 20))
            ->withBasicAuth($username, $password)
            ->acceptJson()
            ->asJson()
            ->post($url, [
                'jsonrpc' => '1.0',
                'id' => 'afrik-' . bin2hex(random_bytes(8)),
                'method' => $method,
                'params' => $params,
            ]);

        $payload = $response->json();

        if (!is_array($payload)) {
            $this->validateHttpResponse($response);
            throw new RuntimeException('Bitcoin Core returned an invalid JSON response.');
        }

        if (array_key_exists('error', $payload) && !empty($payload['error'])) {
            $error = $payload['error'];
            $code = $error['code'] ?? 'unknown';
            $message = $error['message'] ?? 'Unknown Bitcoin RPC error';
            throw new RuntimeException("Bitcoin RPC error ({$code}): {$message}");
        }

        $this->validateHttpResponse($response);

        if (!array_key_exists('result', $payload)) {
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
