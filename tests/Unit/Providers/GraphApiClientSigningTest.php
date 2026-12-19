<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\Graph\GraphApiClient;
use PHPUnit\Framework\TestCase;

final class GraphApiClientSigningTest extends TestCase
{
    public function test_get_signature_includes_the_required_trailing_separator(): void
    {
        $expected = hash_hmac('sha256', '1760000000.GET./transaction?page=1&per_page=20.', 'test-signing-secret');
        self::assertSame($expected, GraphApiClient::signature(
            '1760000000', 'GET', '/transaction?page=1&per_page=20', '', 'test-signing-secret'
        ));
    }

    public function test_post_signature_uses_the_exact_raw_json_body(): void
    {
        $body = '{"amount":1000,"currency":"NGN"}';
        $expected = hash_hmac('sha256', '1760000000.POST./payout.'.$body, 'test-signing-secret');
        self::assertSame($expected, GraphApiClient::signature(
            '1760000000', 'POST', '/payout', $body, 'test-signing-secret'
        ));
    }
}
