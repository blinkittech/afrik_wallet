<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerAccessToken;
use App\Models\User;
use App\Notifications\CustomerVerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CustomerAuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register_and_receives_an_onboarding_token(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Customer One',
            'email' => 'customer-one@example.test',
            'password' => 'StrongPass12345',
            'password_confirmation' => 'StrongPass12345',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'customer-one@example.test')
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonStructure(['data' => ['onboarding_token', 'token_type', 'next_steps']]);

        $user = User::query()->where('email', 'customer-one@example.test')->firstOrFail();
        $this->assertDatabaseHas('customer_access_tokens', ['user_id' => $user->getKey()]);
        Notification::assertSentTo($user, CustomerVerifyEmailNotification::class);
    }

    public function test_customer_wallet_routes_require_email_profile_and_totp_readiness(): void
    {
        $user = User::factory()->create([
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => null,
        ]);
        $secret = str_repeat('A', 32);
        $user->forceFill(['two_factor_secret' => $secret])->save();
        $plain = 'unit-test-secret';
        $token = CustomerAccessToken::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'test',
            'token_hash' => hash('sha256', $plain),
            'abilities' => ['customer'],
            'expires_at' => now()->addDay(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token->id.'|'.$plain)
            ->getJson('/api/customer/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'two_factor_required');
    }

    public function test_customer_can_sign_in_and_must_complete_totp_before_wallet_access(): void
    {
        $user = User::factory()->create([
            'email' => 'customer-login@example.test',
            'password' => 'StrongPass12345',
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => null,
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'StrongPass12345',
        ]);

        $login->assertOk()
            ->assertJsonPath('data.requires_two_factor_setup', true)
            ->assertJsonStructure(['data' => ['onboarding_token']]);

        $token = $login->json('data.onboarding_token');
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/customer/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'two_factor_required');
    }

    public function test_invalid_customer_bearer_token_is_rejected(): void
    {
        $this->withHeader('Authorization', 'Bearer invalid-token')
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }
}
