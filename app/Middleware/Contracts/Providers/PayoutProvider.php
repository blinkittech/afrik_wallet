<?php

namespace App\Middleware\Contracts\Providers;

/**
 * Middleware-owned payout adapter contract.
 * Provider-specific response arrays are confined to Middleware and adapters.
 */
interface PayoutProvider
{
    public function identifier(): string;

    public function countries(): array;

    public function currencies(): array;

    public function operators(): array;

    /** Submit and return the normalized, provider-neutral payout result envelope. */
    public function submit(array $transfer): array;

    /** Query and return the normalized, provider-neutral payout result envelope. */
    public function status(string $providerReference): array;
}
