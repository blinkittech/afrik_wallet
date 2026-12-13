<?php

namespace App\Middleware\Contracts\Providers;

/** Safe, read-only provider configuration diagnostics. Must never return secrets. */
interface PayoutProviderDiagnostics
{
    public function diagnostics(): array;
}
