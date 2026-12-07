<?php

namespace Tests\Feature\Lightning;

use App\Services\Lightning\LndRestClient;
use RuntimeException;
use Tests\TestCase;

class LndRestClientSafetyTest extends TestCase
{
    public function test_lnd_client_refuses_requests_when_lightning_is_disabled(): void
    {
        config(['bitcoin.lightning.enabled' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lightning integration is disabled.');

        app(LndRestClient::class)->getInfo();
    }

    public function test_lnd_client_rejects_non_loopback_rest_hosts(): void
    {
        config([
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.rest_host' => '203.0.113.10',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LND REST must remain bound to localhost.');

        app(LndRestClient::class)->getInfo();
    }
}
