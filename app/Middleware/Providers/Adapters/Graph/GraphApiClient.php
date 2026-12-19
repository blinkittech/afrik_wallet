<?php

namespace App\Middleware\Providers\Adapters\Graph;

use App\Services\Payouts\PayoutProviderEnvironmentResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Graph transport. Signs the exact URI and JSON bytes sent over the wire. */
final class GraphApiClient
{
    public function __construct(private readonly PayoutProviderEnvironmentResolver $environments) {}

    public function activeEnvironment(): string
    {
        return $this->environments->resolve('graph')['environment'];
    }

    public function banks(?string $environmentName = null): array
    {
        return $this->request('GET', '/bank', null, $environmentName);
    }

    public function resolveAccount(string $accountNumber, string $bankCode, ?string $environmentName = null): array
    {
        return $this->request('POST', '/bank/resolve/account', [
            'currency' => 'NGN', 'account_number' => $accountNumber, 'bank_code' => $bankCode,
        ], $environmentName);
    }

    public function createDestination(array $recipient, string $label, ?string $environmentName = null): array
    {
        $environment = $this->environments->resolve('graph', $environmentName);
        $settings = $environment['settings'];
        $accountId = trim((string) ($settings['source_account_id'] ?? ''));
        $sourceType = (string) ($settings['source_type'] ?? 'wallet_account');
        if (! in_array($sourceType, ['wallet_account', 'bank_account'], true)) {
            throw new RuntimeException('Graph source type must be wallet_account or bank_account.');
        }
        if ($accountId === '') {
            throw new RuntimeException('Graph source account ID is not configured for this environment.');
        }

        return $this->request('POST', '/payout-destination', [
            'source_type' => $sourceType,
            'type' => 'nip',
            'account_id' => $accountId,
            'label' => $label,
            'destination_type' => 'bank_account',
            'account_type' => (string) ($recipient['account_type'] ?? 'personal'),
            'bank_code' => (string) ($recipient['bank_code'] ?? ''),
            'account_number' => (string) ($recipient['account_number'] ?? ''),
            'beneficiary_name' => (string) ($recipient['beneficiary_name'] ?? ''),
        ], $environmentName);
    }

    public function createPayout(string $destinationId, int $amountKobo, string $description, string $customReference, ?string $environmentName = null): array
    {
        if ($amountKobo < 1) throw new RuntimeException('Graph payout amount must be positive NGN kobo.');
        return $this->request('POST', '/payout', [
            'destination_id' => $destinationId,
            'amount' => $amountKobo,
            'description' => $description,
            'custom_reference' => $customReference,
        ], $environmentName);
    }

    public function payout(string $payoutId, ?string $environmentName = null): array
    {
        return $this->request('GET', '/payout/'.rawurlencode($payoutId), null, $environmentName);
    }

    /** Deterministic helper for Graph's documented request-signing canonical form. */
    public static function signature(string $timestamp, string $method, string $requestUri, string $rawBody, string $signingSecret): string
    {
        $canonical = $timestamp.'.'.strtoupper($method).'.'.$requestUri.'.'.$rawBody;
        return hash_hmac('sha256', $canonical, $signingSecret);
    }

    private function request(string $method, string $uri, ?array $payload = null, ?string $environmentName = null): array
    {
        $environment = $this->environments->resolve('graph', $environmentName);
        $settings = $environment['settings'];
        $apiKey = trim((string) ($settings['api_key'] ?? ''));
        if ($apiKey === '') throw new RuntimeException('Graph API key is not configured.');
        $baseUrl = rtrim((string) ($environment['base_url'] ?: 'https://api.useoval.com'), '/');
        if (! str_starts_with(strtolower($baseUrl), 'https://')) throw new RuntimeException('Graph API endpoint must use HTTPS.');

        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$apiKey];
        $signingSecret = (string) ($settings['signing_secret'] ?? $settings['signing_token'] ?? '');
        $signingMode = strtolower((string) ($settings['signing_mode'] ?? 'optional'));
        if ($signingMode === 'required' && $signingSecret === '') throw new RuntimeException('Graph signing secret is required but not configured.');
        if ($signingSecret !== '' && $signingMode !== 'off') {
            $timestamp = (string) time();
            $headers['X-Oval-Timestamp'] = $timestamp;
            $headers['X-Oval-Signature'] = self::signature($timestamp, $method, $uri, $body, $signingSecret);
        }

        $pending = Http::withHeaders($headers)->acceptJson()->timeout(25)->connectTimeout(10);
        $response = $payload === null
            ? $pending->send(strtoupper($method), $baseUrl.$uri)
            : $pending->withBody($body, 'application/json')->send(strtoupper($method), $baseUrl.$uri);
        return $this->decode($response);
    }

    private function decode(Response $response): array
    {
        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            $message = is_array($data) ? (string) ($data['message'] ?? $data['error'] ?? 'Graph request failed.') : 'Graph returned an invalid response.';
            throw new RuntimeException('Graph API error ('.$response->status().'): '.mb_substr($message, 0, 300));
        }
        return $data;
    }
}
