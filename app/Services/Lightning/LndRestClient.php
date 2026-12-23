<?php

namespace App\Services\Lightning;

use App\Middleware\Contracts\Nodes\LightningNode;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Authenticated, TLS-verified client for AFRIK's local LND REST gateway. */
class LndRestClient implements LightningNode
{
    /** Execute an operation using one explicit, server-selected LND profile. */
    public function withNetwork(string $network, callable $callback): mixed
    {
        $profileName = match ($network) {
            'main', 'mainnet' => 'mainnet',
            'testnet4' => 'testnet4',
            default => throw new RuntimeException('Unsupported Lightning network selection.'),
        };
        $profile = config('bitcoin.lightning_profiles.' . $profileName);
        if (! is_array($profile)
            || ! (bool) ($profile['enabled'] ?? false)
            || (string) ($profile['network'] ?? '') !== $profileName) {
            throw new RuntimeException('The requested LND network profile is disabled or misconfigured.');
        }

        $previous = config('bitcoin.lightning');
        config(['bitcoin.lightning' => $profile]);
        try {
            return $callback();
        } finally {
            config(['bitcoin.lightning' => $previous]);
        }
    }

    private function request(): PendingRequest
    {
        if (! (bool) config('bitcoin.lightning.enabled', false)) {
            throw new RuntimeException('Lightning integration is disabled.');
        }

        $host = (string) config('bitcoin.lightning.rest_host');
        if (! in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
            throw new RuntimeException('LND REST must remain bound to localhost.');
        }

        $macaroonPath = (string) config('bitcoin.lightning.macaroon_path', '');
        $tlsCertPath = (string) config('bitcoin.lightning.tls_cert_path', '');
        if ($macaroonPath === '' || ! is_readable($macaroonPath)
            || $tlsCertPath === '' || ! is_readable($tlsCertPath)) {
            throw new RuntimeException('LND credentials or TLS certificate are not readable.');
        }

        $macaroon = file_get_contents($macaroonPath);
        if ($macaroon === false || $macaroon === '') {
            throw new RuntimeException('Unable to read the LND macaroon.');
        }

        $port = (int) config('bitcoin.lightning.rest_port');
        $timeout = (int) config('bitcoin.lightning.timeout');
        if ($port < 1 || $port > 65535 || $timeout < 1) {
            throw new RuntimeException('LND REST port or timeout is missing or invalid in the environment configuration.');
        }

        $baseUrl = sprintf(
            'https://%s:%d',
            $host,
            $port
        );

        return Http::baseUrl($baseUrl)
            ->withOptions(['verify' => $tlsCertPath])
            ->withHeaders([
                'Grpc-Metadata-macaroon' => bin2hex($macaroon),
                'Accept' => 'application/json',
            ])
            ->connectTimeout(3)
            ->timeout($timeout);
    }

    public function getInfo(): array
    {
        return $this->send('GET', '/v1/getinfo');
    }

    /** Read-only LND on-chain wallet balance. */
    public function getWalletBalance(): array
    {
        return $this->send('GET', '/v1/balance/block');
    }

    /** Read-only local and remote Lightning channel balances. */
    public function getChannelBalance(): array
    {
        return $this->send('GET', '/v1/balance/channels');
    }

    /** Read-only channel inventory. */
    public function listChannels(): array
    {
        return $this->send('GET', '/v1/channels');
    }

    /** Read-only pending channel operations. */
    public function getPendingChannels(): array
    {
        return $this->send('GET', '/v1/channels/pending');
    }

    /**
     * Legacy one-shot invoice helper. Durable application workflows should
     * persist their preimage first and call createInvoiceWithPreimage().
     */
    public function createInvoice(int $amountSats, string $memo, int $expirySeconds): array
    {
        return $this->createInvoiceWithPreimage($amountSats, $memo, $expirySeconds, random_bytes(32));
    }

    /**
     * Create an invoice using a preimage already durably recorded by AFRIK.
     * This lets AFRIK recover the invoice by its known payment hash if the
     * LND response is lost after the node has created it.
     */
    public function createInvoiceWithPreimage(int $amountSats, string $memo, int $expirySeconds, string $preimage): array
    {
        if ($amountSats < 1 || $expirySeconds < 60 || $expirySeconds > 7200 || strlen($preimage) !== 32) {
            throw new RuntimeException('Invalid Lightning invoice amount, expiry, or preimage.');
        }

        return $this->send('POST', '/v1/invoices', [
            'r_preimage' => base64_encode($preimage),
            'value' => (string) $amountSats,
            'memo' => mb_substr($memo, 0, 120),
            'expiry' => (string) $expirySeconds,
        ]);
    }

    /** Look up an invoice using its 32-byte payment hash encoded as hex. */
    public function lookupInvoice(string $paymentHashHex): array
    {
        $this->paymentHashBytes($paymentHashHex);

        // LND's legacy REST path parameter is r_hash_str, which is hex encoded.
        // Base64 is used for the newer r_hash query parameter, not this path.
        return $this->send('GET', '/v1/invoice/' . strtolower($paymentHashHex), [], true);
    }

    /**
     * Cancel an open invoice using LND's Invoices.CancelInvoice REST endpoint.
     * The JSON body uses standard base64 encoding for the 32-byte payment hash.
     */
    public function cancelInvoice(string $paymentHashHex): array
    {
        $rawHash = $this->paymentHashBytes($paymentHashHex);

        return $this->send('POST', '/v2/invoices/cancel', [
            'payment_hash' => base64_encode($rawHash),
        ]);
    }

    public function decodePaymentRequest(string $paymentRequest): array
    {
        if ($paymentRequest === '' || strlen($paymentRequest) > 5000) {
            throw new RuntimeException('Invalid Lightning payment request.');
        }

        return $this->send('GET', '/v1/payreq/' . rawurlencode($paymentRequest));
    }


    /**
     * Estimate the lower-bound route fee for a fixed-amount BOLT11 invoice.
     * LND's EstimateRouteFee accepts payment_request plus a probe timeout.
     */
    public function estimatePaymentFee(string $paymentRequest, int $timeoutSeconds = 15): array
    {
        if ($paymentRequest === '' || strlen($paymentRequest) > 5000
            || $timeoutSeconds < 1 || $timeoutSeconds > 60) {
            throw new RuntimeException('Invalid Lightning payment request or fee-estimation timeout.');
        }

        return $this->send('POST', '/v2/router/route/estimatefee', [
            'payment_request' => $paymentRequest,
            'timeout' => $timeoutSeconds,
        ]);
    }

    /**
     * Send a Lightning payment and return the final update from LND's
     * newline-delimited streaming response.
     */
    public function sendPayment(string $paymentRequest, int $feeLimitSats, int $timeoutSeconds = 30): array
    {
        if ($paymentRequest === '' || strlen($paymentRequest) > 5000
            || $feeLimitSats < 0 || $timeoutSeconds < 1 || $timeoutSeconds > 300) {
            throw new RuntimeException('Invalid Lightning payment request or fee limit.');
        }

        return $this->sendStream(
            'POST',
            '/v2/router/send',
            [
                'payment_request' => $paymentRequest,
                'fee_limit_sat' => (string) $feeLimitSats,
                'timeout_seconds' => (string) $timeoutSeconds,
            ]
        );
    }

    /**
     * Track a Lightning payment by its 32-byte payment hash and return
     * the final update from LND's newline-delimited stream.
     */
    public function trackPayment(string $paymentHashHex): array
    {
        $rawHash = $this->paymentHashBytes($paymentHashHex);
        $encodedHash = rtrim(strtr(base64_encode($rawHash), '+/', '-_'), '=');

        return $this->sendStream(
            'GET',
            '/v2/router/track/' . rawurlencode($encodedHash)
        );
    }

    /**
     * LND streaming endpoints return newline-delimited JSON rather than
     * a single JSON document. Parse the last valid update.
     */
    private function sendStream(string $method, string $uri, array $payload = []): array
    {
        $request = $this->request();
        $response = $method === 'GET'
            ? $request->get($uri)
            : $request->post($uri, $payload);

        if (! $response->successful()) {
            throw new RuntimeException('LND REST request failed with HTTP ' . $response->status() . '.');
        }

        $body = trim((string) $response->body());
        if ($body === '') {
            throw new RuntimeException('LND REST returned an empty payment stream.');
        }

        $finalUpdate = null;
        foreach (preg_split('/\\r?\\n/', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $update = json_decode($line, true);
            if (is_array($update)) {
                $finalUpdate = $update;
            }
        }

        if (! is_array($finalUpdate)) {
            throw new RuntimeException('LND REST returned an invalid payment stream.');
        }

        return $finalUpdate;
    }

    private function paymentHashBytes(string $paymentHashHex): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/i', $paymentHashHex)) {
            throw new RuntimeException('Invalid Lightning payment hash.');
        }

        $rawHash = hex2bin(strtolower($paymentHashHex));
        if ($rawHash === false || strlen($rawHash) !== 32) {
            throw new RuntimeException('Invalid Lightning payment hash.');
        }

        return $rawHash;
    }

    private function send(string $method, string $uri, array $payload = [], bool $invoiceLookup = false): array
    {
        $request = $this->request();
        $response = $method === 'GET'
            ? $request->get($uri)
            : $request->post($uri, $payload);

        if (! $response->successful()) {
            if ($invoiceLookup && $response->status() === 404) {
                throw new LndInvoiceNotFoundException('LND does not have an invoice for this payment hash.');
            }
            // Avoid exposing raw LND response bodies, which may contain sensitive data.
            throw new RuntimeException('LND REST request failed with HTTP ' . $response->status() . '.');
        }

        $data = $response->json();

        // Empty protobuf responses can be returned as an empty body by some LND builds.
        if ($data === null && $response->successful()) {
            return [];
        }

        if (! is_array($data)) {
            throw new RuntimeException('LND REST returned an invalid JSON response.');
        }

        return $data;
    }
}
