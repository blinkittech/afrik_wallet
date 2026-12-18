<?php

namespace App\Middleware\Pricing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class BitcoinUsdMarketPriceService
{
    private const CACHE_KEY = 'bitcoin:market:btc-usd';

    private const LAST_KNOWN_KEY = 'bitcoin:market:btc-usd:last-known';

    public function getBtcUsd(): ?array
    {
        $cacheSeconds = max(
            30,
            (int) config('services.coingecko.cache_seconds', 60)
        );

        try {
            return Cache::remember(
                self::CACHE_KEY,
                now()->addSeconds($cacheSeconds),
                function () {
                    $request = Http::baseUrl(
                        rtrim(
                            (string) config(
                                'services.coingecko.base_url',
                                'https://api.coingecko.com/api/v3'
                            ),
                            '/'
                        )
                    )
                        ->acceptJson()
                        ->timeout(10)
                        ->retry(2, 250);

                    $apiKey = config('services.coingecko.api_key');

                    if ($apiKey) {
                        $request = $request->withHeaders([
                            'x-cg-demo-api-key' => $apiKey,
                        ]);
                    }

                    $response = $request->get('/simple/price', [
                        'ids' => 'bitcoin',
                        'vs_currencies' => 'usd',
                        'include_last_updated_at' => 'true',
                        'precision' => 'full',
                    ]);

                    $response->throw();

                    $data = $response->json();

                    $rate = $data['bitcoin']['usd'] ?? null;

                    if (!is_numeric($rate) || (float) $rate <= 0) {
                        throw new RuntimeException(
                            'Invalid BTC/USD market price received.'
                        );
                    }

                    $updatedAt = $data['bitcoin']['last_updated_at'] ?? null;

                    $marketPrice = [
                        'rate' => (float) $rate,
                        'retrieved_at' => $updatedAt
                            ? now()->setTimestamp((int) $updatedAt)->toIso8601String()
                            : now()->toIso8601String(),
                        'is_stale' => false,
                    ];

                    Cache::put(
                        self::LAST_KNOWN_KEY,
                        $marketPrice,
                        now()->addDay()
                    );

                    return $marketPrice;
                }
            );
        } catch (Throwable $exception) {
            report($exception);

            $lastKnownPrice = Cache::get(self::LAST_KNOWN_KEY);

            if (is_array($lastKnownPrice)) {
                $lastKnownPrice['is_stale'] = true;

                return $lastKnownPrice;
            }

            return null;
        }
    }
}
