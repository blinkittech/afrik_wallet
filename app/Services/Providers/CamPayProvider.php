<?php

namespace App\Services\Providers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CamPayProvider implements FiatPayoutProvider
{
    private function baseUrl(): string
    {
        return rtrim((string) config('services.campay.base_url'), '/');
    }

    private function token(): string
    {
        return Cache::remember('campay:api-token:' . sha1($this->baseUrl() . '|' . (string) config('services.campay.username')), now()->addMinutes(4), function () {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('services.campay.timeout', 15))
                ->post($this->baseUrl() . '/token/', [
                    'username' => config('services.campay.username'),
                    'password' => config('services.campay.password'),
                ]);
            $response->throw();
            $token = $response->json('token');

            if (! is_string($token) || $token === '') {
                throw new RuntimeException('CamPay authentication did not return an access token.');
            }

            return $token;
        });
    }

    private function request()
    {
        return Http::acceptJson()
            ->asJson()
            ->withToken($this->token(), 'Token')
            ->timeout((int) config('services.campay.timeout', 15));
    }

    public function submit(array $transfer): array
    {
        $response = $this->request()->post($this->baseUrl() . '/withdraw/', [
            'amount' => (string) $transfer['amount'],
            'currency' => (string) $transfer['currency'],
            'to' => $transfer['recipient'],
            'description' => $transfer['description'],
            'external_reference' => $transfer['external_reference'],
        ]);
        $response->throw();
        return $response->json() ?? [];
    }

    public function status(string $providerReference): array
    {
        $response = $this->request()->get(
            $this->baseUrl() . '/transaction/' . rawurlencode($providerReference) . '/'
        );
        $response->throw();
        return $response->json() ?? [];
    }
}
