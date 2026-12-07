<?php

namespace App\Services\Fiat;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class UsdXafRateService
{
    public function getRate(): array
    {
        return Cache::remember('fx:usd-xaf:latest', now()->addSeconds(max(60, (int) config('services.usd_xaf.cache_seconds', 300))), function () {
            $base = rtrim((string) config('services.usd_xaf.base_url'), '/');
            $response = Http::acceptJson()->timeout(10)->retry(2, 250)->get($base . '/USD');
            $response->throw();
            $data = $response->json();
            $rate = $data['rates']['XAF'] ?? null;

            if (! is_numeric($rate) || (float) $rate <= 0) {
                throw new RuntimeException('A valid USD/XAF exchange rate was not returned.');
            }

            return [
                'rate' => (string) $rate,
                'source' => 'open.er-api.com',
                'retrieved_at' => $data['time_last_update_utc'] ?? now()->toIso8601String(),
            ];
        });
    }
}
