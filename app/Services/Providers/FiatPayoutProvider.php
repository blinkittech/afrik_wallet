<?php

namespace App\Services\Providers;

/**
 * Standard contract for country-specific fiat payout provider adapters.
 * Provider-specific authentication and HTTP formats stay inside each adapter.
 */
interface FiatPayoutProvider
{
    public function identifier(): string;

    public function countries(): array;

    public function currencies(): array;

    public function operators(): array;

    public function submit(array $transfer): array;

    public function status(string $providerReference): array;
}
