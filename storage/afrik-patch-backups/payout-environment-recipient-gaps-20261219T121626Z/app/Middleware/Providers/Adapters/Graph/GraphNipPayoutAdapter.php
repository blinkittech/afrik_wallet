<?php

namespace App\Middleware\Providers\Adapters\Graph;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Models\PayoutTransaction;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentSchema;
use App\Middleware\Contracts\Providers\PayoutProviderEnvironmentTester;
use RuntimeException;

/** Nigerian NIP bank payout adapter. Provider payloads remain inside Middleware. */
final class GraphNipPayoutAdapter implements PayoutProvider, PayoutRailCapabilities, PayoutProviderEnvironmentSchema, PayoutProviderEnvironmentTester, \App\Middleware\Contracts\Providers\PayoutRecipientSchema
{
    public function __construct(private readonly GraphApiClient $client) {}

    public function identifier(): string { return 'graph'; }
    public function countries(): array { return ['NG']; }
    public function currencies(): array { return ['NGN']; }
    public function operators(): array { return []; }
    public function rails(): array { return ['nip_bank_transfer']; }

    public function recipientFields(string $country, string $currency, string $rail): array
    {
        if (strtoupper($country) !== 'NG' || strtoupper($currency) !== 'NGN' || strtolower($rail) !== 'nip_bank_transfer') {
            return [];
        }
        return [
            'account_number' => ['label' => 'Bank account number', 'type' => 'string', 'required' => true, 'pattern' => '^[0-9]{10}$', 'max_length' => 10],
            'bank_code' => ['label' => 'Bank code', 'type' => 'string', 'required' => true, 'max_length' => 32],
            'beneficiary_name' => ['label' => 'Beneficiary name', 'type' => 'string', 'required' => true, 'max_length' => 120],
            'account_type' => ['label' => 'Account type', 'type' => 'enum', 'required' => false, 'options' => ['personal', 'business']],
        ];
    }

    public function environmentSchema(): array
    {
        return [
            'base_url' => ['label' => 'API base URL', 'type' => 'url', 'required_when_active' => true],
            'settings' => [
                'api_key' => ['label' => 'API key', 'type' => 'secret', 'required_when_active' => true],
                'signing_secret' => ['label' => 'Request signing secret', 'type' => 'secret', 'required_when_active' => false],
                'source_account_id' => ['label' => 'Source account ID', 'type' => 'string', 'required_when_active' => true],
                'source_type' => ['label' => 'Source account type', 'type' => 'enum', 'options' => ['wallet_account', 'bank_account'], 'required_when_active' => true],
                'signing_mode' => ['label' => 'Request signing mode', 'type' => 'enum', 'options' => ['off', 'optional', 'required'], 'required_when_active' => true],
            ],
            'required_all_when_active' => ['api_key', 'source_account_id', 'source_type', 'signing_mode'],
            'required_by_environment' => ['production' => ['signing_secret']],
            'required_values' => ['production' => ['signing_mode' => 'required']],
        ];
    }

    public function testEnvironment(string $environment): array
    {
        $banks = $this->client->banks($environment);
        return ['connected' => true, 'authentication' => 'passed', 'bank_directory_entries' => count($banks)];
    }

    public function banks(): array { return $this->client->banks(); }

    public function resolveAccount(array $recipient): array
    {
        $account = trim((string) ($recipient['account_number'] ?? ''));
        $bank = trim((string) ($recipient['bank_code'] ?? ''));
        if (! preg_match('/^\d{10}$/', $account) || $bank === '') {
            throw new RuntimeException('A valid 10-digit Nigerian account number and bank code are required.');
        }
        return $this->client->resolveAccount($account, $bank);
    }

    public function submit(array $transfer): array
    {
        $details = (array) ($transfer['recipient_details'] ?? []);
        $account = trim((string) ($details['account_number'] ?? ''));
        $bankCode = trim((string) ($details['bank_code'] ?? ''));
        $beneficiary = trim((string) ($details['beneficiary_name'] ?? ''));
        if (! preg_match('/^\d{10}$/', $account) || $bankCode === '' || $beneficiary === '') {
            throw new RuntimeException('Graph NIP recipient must contain a resolved 10-digit account number, bank code and beneficiary name.');
        }
        if (strtoupper((string) ($transfer['currency'] ?? '')) !== 'NGN') {
            throw new RuntimeException('Graph NIP only supports NGN payouts.');
        }
        $externalReference = trim((string) ($transfer['external_reference'] ?? ''));
        if ($externalReference === '') {
            throw new RuntimeException('Graph NIP requires the canonical AFRIK payout reference.');
        }

        // Persist the selected environment before the first network request. If
        // destination creation or payout submission times out, reconciliation
        // must never follow a later admin environment switch.
        $environment = $this->client->activeEnvironment();
        $this->pinEnvironment($externalReference, $environment);

        $destination = $this->client->createDestination($details, 'AFRIK '.$beneficiary, $environment);
        $destinationData = (array) ($destination['data'] ?? $destination);
        $destinationId = (string) ($destinationData['id'] ?? $destinationData['destination_id'] ?? '');
        if ($destinationId === '') throw new RuntimeException('Graph did not return a payout destination ID.');
        $payout = $this->client->createPayout(
            $destinationId,
            (int) ($transfer['amount'] ?? 0),
            (string) ($transfer['description'] ?? 'AFRIK NIP payout'),
            $externalReference,
            $environment,
        );
        $data = (array) ($payout['data'] ?? $payout);
        return self::normalizeResponse($data, $destinationId, $externalReference, null, $account)
            + ['environment' => $environment];
    }

    public function status(string $providerReference): array
    {
        $transaction = PayoutTransaction::query()->where('provider', 'graph')
            ->where('provider_reference', $providerReference)->first();
        if (! $transaction) {
            throw new RuntimeException('Graph reconciliation requires a canonical payout record with a pinned provider environment.');
        }
        $environment = trim((string) $transaction->provider_environment);
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('The Graph payout has no pinned provider environment. Refusing to query the currently active environment.');
        }

        $response = $this->client->payout($providerReference, $environment);
        $data = (array) ($response['data'] ?? $response);
        $storedResponse = is_array($transaction->provider_response) ? $transaction->provider_response : [];
        $expectedDestinationId = isset($storedResponse['destination_id']) ? (string) $storedResponse['destination_id'] : null;
        $details = is_array($transaction->recipient_details) ? $transaction->recipient_details : [];
        $expectedAccount = isset($details['account_number']) ? (string) $details['account_number'] : null;

        return self::normalizeResponse(
            $data,
            $expectedDestinationId,
            (string) $transaction->reference,
            $expectedDestinationId,
            $expectedAccount,
        ) + ['environment' => $environment];
    }

    /** Convert Graph payout data to the strict provider-neutral settlement envelope. */
    public static function normalizeResponse(
        array $data,
        ?string $destinationId = null,
        ?string $expectedReference = null,
        ?string $expectedDestinationId = null,
        ?string $expectedAccountNumber = null,
    ): array {
        $rawStatus = strtolower((string) (self::findScalar($data, ['status', 'payout_status', 'transaction_status']) ?? 'pending'));
        $statusKey = trim((string) preg_replace('/[^a-z0-9]+/', '_', $rawStatus), '_');
        $status = match ($statusKey) {
            'success', 'successful', 'completed', 'succeeded', 'payout_successful', 'transaction_successful' => 'SUCCESSFUL',
            'failed', 'rejected', 'cancelled', 'canceled', 'payout_failed', 'transaction_failed' => 'FAILED',
            'processing', 'in_progress', 'payout_processing', 'transaction_processing' => 'PROCESSING',
            default => 'PENDING',
        };

        $reference = self::extractProviderReference($data);
        $reportedReference = self::uniqueScalar($data, ['custom_reference', 'external_reference'], 'external payout reference');
        if ($reportedReference !== null && $expectedReference !== null
            && ! hash_equals($expectedReference, $reportedReference)) {
            throw new RuntimeException('Graph payout AFRIK reference does not match the canonical payout.');
        }
        $externalReference = $reportedReference ?? $expectedReference;

        $reportedDestination = self::uniqueScalar($data, ['destination_id', 'payout_destination_id'], 'destination identifier');
        if ($reportedDestination !== null && $expectedDestinationId !== null
            && ! hash_equals($expectedDestinationId, $reportedDestination)) {
            throw new RuntimeException('Graph payout destination does not match the authorized beneficiary destination.');
        }
        $resolvedDestination = $reportedDestination ?? $destinationId ?? $expectedDestinationId;

        $reportedCurrency = self::uniqueScalar($data, ['currency'], 'payout currency');
        $currency = strtoupper($reportedCurrency ?? 'NGN');
        $reportedAmount = self::uniqueScalar($data, ['amount', 'payout_amount'], 'payout amount');
        $amount = $reportedAmount !== null && preg_match('/^\d+(?:\.0+)?$/', $reportedAmount)
            ? (int) $reportedAmount : null;
        $reportedAccount = self::uniqueScalar($data, ['account_number', 'recipient_account_number', 'beneficiary_account_number'], 'beneficiary account number');
        if ($reportedAccount !== null && $expectedAccountNumber !== null
            && ! hash_equals($expectedAccountNumber, $reportedAccount)) {
            throw new RuntimeException('Graph payout beneficiary account does not match the authorized recipient.');
        }

        $normalized = [
            'provider' => 'graph',
            'status' => $status,
            'reference' => $reference,
            'external_reference' => $externalReference,
            'destination_id' => $resolvedDestination,
            'currency' => $currency,
            'amount' => $amount,
            'provider_status' => $rawStatus,
        ];
        if ($reportedAccount !== null) $normalized['to'] = $reportedAccount;
        return $normalized;
    }

    private function pinEnvironment(string $reference, string $environment): void
    {
        $transaction = PayoutTransaction::query()->where('provider', 'graph')->where('reference', $reference)->first();
        if (! $transaction) return; // Standalone diagnostics are not customer payouts.
        $existing = trim((string) $transaction->provider_environment);
        if ($existing !== '' && $existing !== $environment) {
            throw new RuntimeException('The Graph payout environment is already pinned and cannot be changed.');
        }
        if ($existing === '') {
            $transaction->forceFill(['provider_environment' => $environment])->save();
        }
    }

    private static function uniqueScalar(array $payload, array $keys, string $label): ?string
    {
        $values = [];
        foreach ($keys as $key) {
            $values = array_merge($values, self::findScalarsForKey($payload, $key, ['source_account', 'source']));
        }
        $values = array_values(array_unique($values));
        if (count($values) > 1) {
            throw new RuntimeException('Graph returned conflicting '.$label.' values. Refusing payout reconciliation.');
        }
        return $values[0] ?? null;
    }

    private static function findScalar(array $payload, array $keys): mixed
    {
        return self::uniqueScalar($payload, $keys, 'payout response field');
    }

    /**
     * Graph can wrap transaction identifiers in transaction, payout, result,
     * or data objects. Prefer the provider's transaction ID over generic IDs
     * and never mistake AFRIK's custom_reference for a provider reference.
     */
    public static function extractProviderReference(array $payload): ?string
    {
        foreach (['transaction_id', 'payout_id', 'id', 'reference'] as $key) {
            $values = self::findScalarsForKey($payload, $key, ['destination', 'payout_destination', 'recipient', 'beneficiary', 'bank', 'account', 'source_account', 'source']);
            $values = array_values(array_unique($values));
            if (count($values) > 1) {
                throw new RuntimeException('Graph returned conflicting '.$key.' values. Payout reference is ambiguous.');
            }
            if (count($values) === 1) {
                return $values[0];
            }
        }

        return null;
    }

    private static function findScalarsForKey(array $payload, string $key, array $excludedChildren = []): array
    {
        $found = [];
        foreach ($payload as $name => $value) {
            if ((string) $name === $key && is_scalar($value)) {
                $candidate = trim((string) $value);
                if ($candidate !== '') $found[] = $candidate;
            }
            if (is_array($value) && ! in_array(strtolower((string) $name), $excludedChildren, true)) {
                $found = array_merge($found, self::findScalarsForKey($value, $key, $excludedChildren));
            }
        }
        return $found;
    }

}
