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
        if (!config('bitcoin.enabled')) {
            throw new RuntimeException(
                'Bitcoin RPC integration is disabled.'
            );
        }

        $baseUrl = rtrim(config('bitcoin.url'), '/');

        $username = config('bitcoin.username');
        $password = config('bitcoin.password');

        if (empty($username) || empty($password)) {
            throw new RuntimeException(
                'Bitcoin RPC credentials are not configured.'
            );
        }

        $url = $baseUrl . '/';

        if ($useWallet) {
            $wallet = config('bitcoin.wallet');

            if (empty($wallet)) {
                throw new RuntimeException(
                    'Bitcoin RPC wallet is not configured.'
                );
            }

            $url .= 'wallet/' . rawurlencode($wallet);
        }

        $response = Http::timeout(
            (int) config('bitcoin.timeout', 20)
        )
            ->withBasicAuth($username, $password)
            ->acceptJson()
            ->asJson()
            ->post($url, [
                'jsonrpc' => '1.0',
                'id' => 'afrik-' . bin2hex(random_bytes(8)),
                'method' => $method,
                'params' => $params,
            ]);

        /*
         * Bitcoin Core can return HTTP 500 for a valid JSON-RPC error.
         * Read the response body before interpreting the HTTP status.
         */
        $payload = $response->json();

        if (!is_array($payload)) {
            $this->validateHttpResponse($response);

            throw new RuntimeException(
                'Bitcoin Core returned an invalid JSON response.'
            );
        }

        /*
         * Extract the actual Bitcoin Core RPC error.
         */
        if (
            array_key_exists('error', $payload)
            && !empty($payload['error'])
        ) {
            $error = $payload['error'];

            $code = $error['code'] ?? 'unknown';
            $message = $error['message'] ?? 'Unknown Bitcoin RPC error';

            throw new RuntimeException(
                "Bitcoin RPC error ({$code}): {$message}"
            );
        }

        /*
         * Handle HTTP failures that did not contain a usable RPC error.
         */
        $this->validateHttpResponse($response);

        if (!array_key_exists('result', $payload)) {
            throw new RuntimeException(
                'Bitcoin RPC response does not contain a result.'
            );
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
