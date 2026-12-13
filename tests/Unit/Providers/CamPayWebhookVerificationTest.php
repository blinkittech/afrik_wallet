<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\CamPay\CamPayApiClient;
use Tests\TestCase;

class CamPayWebhookVerificationTest extends TestCase
{
    public function test_valid_hs256_webhook_is_verified(): void
    {
        $secret = 'test-webhook-secret';
        config(['services.campay.webhook_key' => $secret]);
        $header = $this->encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $payload = $this->encode(['iat' => time(), 'exp' => time() + 300]);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '=');

        $this->assertTrue((app(CamPayApiClient::class))->verifyWebhook([
            'signature' => $header.'.'.$payload.'.'.$signature,
        ]));
    }

    public function test_invalid_signature_is_rejected(): void
    {
        config(['services.campay.webhook_key' => 'test-webhook-secret']);
        $this->assertFalse((app(CamPayApiClient::class))->verifyWebhook(['signature' => 'a.b.c']));
    }

    public function test_expired_webhook_is_rejected(): void
    {
        $secret = 'test-webhook-secret';
        config(['services.campay.webhook_key' => $secret]);
        $header = $this->encode(['alg' => 'HS256']);
        $payload = $this->encode(['exp' => time() - 10]);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '=');

        $this->assertFalse((app(CamPayApiClient::class))->verifyWebhook([
            'signature' => $header.'.'.$payload.'.'.$signature,
        ]));
    }

    private function encode(array $value): string
    {
        return rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
    }
}
