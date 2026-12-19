<?php

namespace App\Middleware\Contracts\Providers;

/**
 * Adapter-owned, safe schema describing administrator-configurable settings.
 * Values are never returned by this contract, only field metadata.
 */
interface PayoutProviderEnvironmentSchema
{
    /**
     * @return array{
     *   base_url?: array<string, mixed>,
     *   settings: array<string, array<string, mixed>>,
     *   required_any?: array<int, array<int, string>>,
     *   required_all_when_active?: array<int, string>
     * }
     */
    public function environmentSchema(): array;
}
