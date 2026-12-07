<?php

namespace App\Services\Providers;

/**
 * Provider boundary for fiat disbursements. Future bank-transfer adapters
 * (for example NGN) can implement the same submission/status contract.
 */
interface FiatPayoutProvider
{
    public function submit(array $transfer): array;
    public function status(string $providerReference): array;
}
