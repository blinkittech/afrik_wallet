<?php

namespace App\Middleware\Contracts\Providers;

/** Adapter-owned recipient data contract exposed to Admin and Customer APIs. */
interface PayoutRecipientSchema
{
    /** @return array<string, array<string, mixed>> Field name => validation metadata. */
    public function recipientFields(string $country, string $currency, string $rail): array;
}
