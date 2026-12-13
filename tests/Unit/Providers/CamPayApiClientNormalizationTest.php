<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\CamPay\CamPayApiClient;
use Tests\TestCase;

class CamPayApiClientNormalizationTest extends TestCase
{
    public function test_api_response_is_normalized_to_afrik_fields(): void
    {
        $result = app(CamPayApiClient::class)->normalizeResult([
            'reference' => 'CP-123',
            'external_reference' => 'AFRIK-123',
            'status' => 'successful',
            'currency' => 'xaf',
            'amount' => '1500',
            'phone_number' => '237670000000',
            'operator' => 'mtn',
        ]);

        $this->assertSame('campay', $result['provider']);
        $this->assertSame('SUCCESSFUL', $result['status']);
        $this->assertSame('XAF', $result['currency']);
        $this->assertSame('AFRIK-123', $result['external_reference']);
        $this->assertSame('CP-123', $result['reference']);
        $this->assertSame('237670000000', $result['to']);
        $this->assertSame('MTN', $result['operator']);
        $this->assertSame('1500', $result['amount']);
    }

    public function test_webhook_normalization_removes_signature_from_raw_payload(): void
    {
        $event = app(CamPayApiClient::class)->normalizeWebhook([
            'reference' => 'CP-456',
            'external_reference' => 'AFRIK-456',
            'status' => 'FAILED',
            'currency' => 'XAF',
            'phone_number' => '237670000000',
            'signature' => 'sensitive-jwt',
        ]);

        $this->assertSame('AFRIK-456', $event['external_reference']);
        $this->assertArrayNotHasKey('signature', $event['raw']);
    }
}
