<?php

namespace App\Middleware\Contracts\Providers;

/** Performs a bounded, read-only connectivity/authentication check. */
interface PayoutProviderEnvironmentTester
{
    /** @return array<string, mixed> Safe result only, never credentials or raw provider payloads. */
    public function testEnvironment(string $environment): array;
}
