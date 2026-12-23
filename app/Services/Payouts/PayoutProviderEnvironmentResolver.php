<?php

namespace App\Services\Payouts;

use App\Models\PayoutProviderEnvironment;
use RuntimeException;

/** Resolves an explicitly selected, server-side provider environment. */
final class PayoutProviderEnvironmentResolver
{
    public function resolve(string $provider, ?string $environment = null): array
    {
        $provider = strtolower(trim($provider));

        if ($environment === null || trim($environment) === '') {
            $record = PayoutProviderEnvironment::query()
                ->where('provider_identifier', $provider)
                ->where('enabled', true)
                ->where('active', true)
                ->first();

            if (! $record) {
                throw new RuntimeException('No enabled active payout provider environment is configured. AFRIK will not fall back to Sandbox or another environment.');
            }

            return $this->fromRecord($record);
        }

        $environment = strtolower(trim($environment));
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Unsupported payout provider environment.');
        }

        // Explicit environments are used for already-pinned payouts and their
        // reconciliation/webhook lifecycle. Keep the saved credentials
        // available even if an administrator has since disabled that
        // environment. New payout routing is separately blocked by the
        // provider registry unless an enabled, verified environment is active.
        $record = PayoutProviderEnvironment::query()
            ->where('provider_identifier', $provider)
            ->where('environment', $environment)
            ->first();

        if (! $record) {
            throw new RuntimeException("The {$provider} {$environment} environment is not configured. AFRIK will not fall back to another environment.");
        }

        return $this->fromRecord($record);
    }

    private function fromRecord(PayoutProviderEnvironment $record): array
    {
        return [
            'provider' => $record->provider_identifier,
            'environment' => $record->environment,
            'base_url' => $record->base_url,
            'settings' => is_array($record->settings) ? $record->settings : [],
        ];
    }
}
