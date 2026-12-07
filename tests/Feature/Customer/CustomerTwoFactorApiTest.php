<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class CustomerTwoFactorApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_enroll_totp_and_receive_recovery_codes_once(): void
    {
        $user = User::factory()->create(['profile_completed_at' => now()]);
        $plain = 'onboarding-secret';
        $token = CustomerAccessToken::query()->create([
            'user_id' => $user->getKey(),
            'name' => 'onboarding',
            'token_hash' => hash('sha256', $plain),
            'abilities' => ['customer'],
            'expires_at' => now()->addDay(),
        ]);

        $headers = ['Authorization' => 'Bearer '.$token->id.'|'.$plain];
        $setup = $this->withHeaders($headers)->postJson('/api/auth/two-factor/setup');
        $setup->assertOk()->assertJsonStructure(['data' => ['secret', 'qr_code_data_uri']]);

        $secret = $setup->json('data.secret');
        $code = (new Google2FA())->getCurrentOtp($secret);
        $confirm = $this->withHeaders($headers)->postJson('/api/auth/two-factor/confirm', ['code' => $code]);

        $confirm->assertOk()->assertJsonCount(10, 'data.recovery_codes');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertCount(10, $user->fresh()->two_factor_recovery_codes);
    }

    public function test_login_requires_a_fresh_totp_step_and_rejects_replay(): void
    {
        $secret = (new Google2FA())->generateSecretKey();
        $currentStep = intdiv(time(), 30);
        $user = User::factory()->create([
            'password' => 'StrongPass12345',
            'profile_completed_at' => now(),
            'two_factor_secret' => $secret,
            'two_factor_enabled_at' => now(),
            'two_factor_last_used_at_step' => $currentStep,
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'StrongPass12345',
        ]);
        $login->assertStatus(202);

        $code = (new Google2FA())->getCurrentOtp($secret);
        $challenge = $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $login->json('data.challenge_token'),
            'code' => $code,
        ]);

        $challenge->assertUnprocessable()->assertJsonPath('error.code', 'invalid_two_factor_code');
        $this->assertDatabaseHas('customer_auth_challenges', ['user_id' => $user->getKey(), 'attempts' => 1]);
    }
    public function test_login_challenge_accepts_a_fresh_totp_once_and_issues_a_customer_token(): void
    {
        $secret = (new Google2FA())->generateSecretKey();
        $currentStep = intdiv(time(), 30);
        $user = User::factory()->create([
            'email' => 'totp-login@example.test',
            'email_verified_at' => now(),
            'password' => 'StrongPass12345',
            'profile_completed_at' => now(),
            'two_factor_secret' => $secret,
            'two_factor_enabled_at' => now(),
            'two_factor_last_used_at_step' => $currentStep - 1,
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'StrongPass12345',
        ]);
        $login->assertStatus(202)
            ->assertJsonPath('data.requires_two_factor', true);

        $challengeToken = $login->json('data.challenge_token');
        $code = (new Google2FA())->getCurrentOtp($secret);
        $challenge = $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $challengeToken,
            'code' => $code,
        ]);

        $challenge->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['access_token', 'token_type', 'expires_at']]);

        $accessToken = $challenge->json('data.access_token');
        $this->withToken($accessToken)
            ->getJson('/api/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.wallet', null);

        $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $challengeToken,
            'code' => $code,
        ])->assertUnauthorized()
            ->assertJsonPath('error.code', 'challenge_expired');
    }

}
