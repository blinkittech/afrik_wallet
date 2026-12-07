<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerAuthBoundaryIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_tokens_are_not_developer_api_keys_and_developer_keys_are_not_customer_tokens(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
        ]);

        $secret = 'customer-only-token-secret';
        $token = CustomerAccessToken::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'boundary-test',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['customer'],
            'expires_at' => now()->addDay(),
        ]);

        $this->withToken($token->id.'|'.$secret)
            ->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_api_key');

        $this->withToken('developer-prefix.developer-secret')
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }
}
