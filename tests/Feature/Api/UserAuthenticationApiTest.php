<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Wallet;
use App\Models\LightningPayment;
use App\Services\Lightning\LightningWalletService;
use App\Notifications\UserVerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class UserAuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_uuid_user_and_required_phone_profile(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', [
            'email' => 'api-user@example.test',
            'phone' => '+237670000123',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'api-user@example.test')
            ->assertJsonPath('data.user.email_verified', false);

        $user = User::query()->where('email', 'api-user@example.test')->firstOrFail();
        $this->assertTrue((bool) preg_match('/^[0-9a-f-]{36}$/i', $user->getKey()));
        $response->assertJsonPath('data.user.uuid', $user->getKey());
        $this->assertArrayNotHasKey('id', $response->json('data.user'));
        $this->assertSame('+237670000123', $user->profile()->value('phone_e164'));
        Notification::assertSentTo($user, UserVerifyEmailNotification::class);
        $this->assertNotNull($user->fresh()->api_token_hash);
        $this->assertNotSame($response->json('data.access_token'), $user->fresh()->api_token_hash);
    }

    private function issueToken(User $user): string
    {
        $token = \Illuminate\Support\Str::random(80);

        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return $token;
    }

    public function test_two_factor_enrollment_confirmation_has_a_dedicated_rate_limit(): void
    {
        $route = app('router')->getRoutes()->getByName('api.auth.two-factor.confirm');

        $this->assertNotNull($route);
        $this->assertContains('throttle:5,1', $route->gatherMiddleware());
    }

    public function test_registration_requires_email_phone_and_confirmed_password(): void
    {
        $this->postJson('/api/auth/register', [
            'email' => 'missing-phone@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create(['email' => 'login-invalid@example.test']);

        $this->postJson('/api/auth/login', [
            'email' => 'login-invalid@example.test',
            'password' => 'WrongPassword123!',
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_credentials');
    }

    public function test_expired_user_api_token_is_rejected(): void
    {
        $user = User::factory()->create();
        $plainToken = \Illuminate\Support\Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->subSecond(),
        ])->save();

        $this->withToken($plainToken)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_signed_email_verification_and_profile_completion_work(): void
    {
        Notification::fake();
        $registration = $this->postJson('/api/auth/register', [
            'email' => 'verify@example.test',
            'phone' => '+237670000124',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ])->assertCreated();

        $user = User::query()->where('email', 'verify@example.test')->firstOrFail();
        // The N9NE handoff preserves the relative AFRIK API path and its
        // signed query string while changing only the public-facing host.
        // Generate the same relative signature used by the verification mail.
        $url = URL::temporarySignedRoute('api.auth.email.verify', now()->addHour(), [
            'uuid' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ], false);
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->getJson($path)->assertOk()->assertJsonPath('success', true);

        $token = $registration->json('data.access_token');
        $this->withToken($token)->putJson('/api/auth/profile', [
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Test Street',
        ])->assertOk()->assertJsonPath('data.user.profile_completed', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNotNull($user->fresh()->profile_completed_at);
    }

    public function test_user_can_update_their_phone_number_in_the_profile(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
        ]);
        $user->profile()->create(['phone_e164' => '+237670000123']);
        $token = $this->issueToken($user);

        $this->withToken($token)->putJson('/api/auth/profile', [
            'phone' => '+237670000456',
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Updated Street',
        ])->assertOk()->assertJsonPath('data.user.phone', '+237670000456');

        $this->assertDatabaseHas('user_profiles', ['user_id' => $user->getKey(), 'phone_e164' => '+237670000456']);
        $audit = \App\Models\ActivityLog::query()->where('event', 'profile.completed')->latest('id')->firstOrFail();
        $this->assertSame('+237670000123', $audit->metadata['before']['phone']);
        $this->assertSame('+237670000456', $audit->metadata['after']['phone']);
    }

    public function test_user_cannot_update_profile_to_another_users_phone_number(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
        ]);
        $user->profile()->create(['phone_e164' => '+237670000123']);
        $anotherUser = User::factory()->create();
        $anotherUser->profile()->create(['phone_e164' => '+237670000456']);

        $this->withToken($this->issueToken($user))->putJson('/api/auth/profile', [
            'phone' => '+237670000456',
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Updated Street',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_wallet_settings_include_bitcoin_and_lightning_networks_before_wallet_provisioning(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $token = $this->issueToken($user);

        $this->withToken($token)->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.network', config('bitcoin.network'))
            ->assertJsonPath('data.lightning_network', config('bitcoin.lightning.network'))
            ->assertJsonPath('data.wallet', null);
    }

    public function test_wallet_access_is_blocked_until_two_factor_is_enabled(): void
    {
        Notification::fake();
        $registration = $this->postJson('/api/auth/register', [
            'email' => 'gated@example.test',
            'phone' => '+237670000125',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ])->assertCreated();
        $user = User::query()->where('email', 'gated@example.test')->firstOrFail();
        $user->markEmailAsVerified();
        $user->forceFill(['profile_completed_at' => now()])->save();

        $this->withToken($registration->json('data.access_token'))
            ->getJson('/api/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'two_factor_required');
    }

    public function test_two_factor_enrollment_and_recovery_code_login_issue_api_token(): void
    {
        Notification::fake();
        $registration = $this->postJson('/api/auth/register', [
            'email' => 'twofactor@example.test',
            'phone' => '+237670000126',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ])->assertCreated();

        $user = User::query()->where('email', 'twofactor@example.test')->firstOrFail();
        $user->markEmailAsVerified();
        $user->forceFill(['profile_completed_at' => now()])->save();
        $token = $registration->json('data.access_token');

        $setup = $this->withToken($token)->postJson('/api/auth/two-factor/setup')
            ->assertOk()->assertJsonStructure(['data' => ['secret', 'qr_code_data_uri']]);
        $secret = $setup->json('data.secret');
        $code = (new Google2FA())->getCurrentOtp($secret);

        $confirmed = $this->withToken($token)->postJson('/api/auth/two-factor/confirm', ['code' => $code])
            ->assertOk()->assertJsonCount(10, 'data.recovery_codes');
        $recoveryCode = $confirmed->json('data.recovery_codes.0');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $login = $this->postJson('/api/auth/login', [
            'email' => 'twofactor@example.test',
            'password' => 'StrongPassword123!',
        ])->assertStatus(202)->assertJsonPath('data.requires_two_factor', true);

        $challenge = $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $login->json('data.challenge_token'),
            'code' => $recoveryCode,
        ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'token_type', 'expires_at']]);

        $newToken = $challenge->json('data.access_token');
        $this->withToken($newToken)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.uuid', $user->getKey())
            ->assertJsonPath('data.user.security.two_factor_enabled', true)
            ->assertJsonPath('data.user.security.recovery_codes_remaining', 9);
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }


    public function test_totp_login_challenge_accepts_a_new_step_and_rejects_replay(): void
    {
        Notification::fake();

        $registration = $this->postJson('/api/auth/register', [
            'email' => 'totp-login@example.test',
            'phone' => '+237670000127',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ])->assertCreated();

        $user = User::query()->where('email', 'totp-login@example.test')->firstOrFail();
        $user->markEmailAsVerified();
        $user->forceFill(['profile_completed_at' => now()])->save();

        $onboardingToken = $registration->json('data.access_token');
        $setup = $this->withToken($onboardingToken)
            ->postJson('/api/auth/two-factor/setup')
            ->assertOk();
        $secret = $setup->json('data.secret');
        $google2fa = new Google2FA();
        $this->withToken($onboardingToken)
            ->postJson('/api/auth/two-factor/confirm', [
                'code' => $google2fa->getCurrentOtp($secret),
            ])->assertOk();

        $login = $this->postJson('/api/auth/login', [
            'email' => 'totp-login@example.test',
            'password' => 'StrongPassword123!',
        ])->assertStatus(202);

        // The next TOTP step is accepted within the configured one-step window.
        $usedStep = (int) $user->fresh()->two_factor_last_used_at_step;
        $nextStepCode = $google2fa->oathTotp($secret, $usedStep + 1);
        $challengePayload = [
            'challenge_token' => $login->json('data.challenge_token'),
            'code' => $nextStepCode,
        ];

        $this->postJson('/api/auth/two-factor/challenge', $challengePayload)
            ->assertOk()
            ->assertJsonPath('success', true);

        $replayLogin = $this->postJson('/api/auth/login', [
            'email' => 'totp-login@example.test',
            'password' => 'StrongPassword123!',
        ])->assertStatus(202);

        $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $replayLogin->json('data.challenge_token'),
            'code' => $nextStepCode,
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_two_factor_code');
    }

    public function test_user_lightning_creation_requires_a_uuid_idempotency_key(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $token = $this->issueToken($user);

        $this->withToken($token)->postJson('/api/lightning/invoices', [
            'amount_sats' => 10000,
            'memo' => 'Test deposit',
        ])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->withToken($token)->postJson('/api/lightning/payments', [
            'payment_request' => 'lnbc1invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }

    public function test_customer_can_cancel_an_outgoing_lightning_payment_before_authorization(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        $token = $this->issueToken($user);
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);
        $payment = LightningPayment::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'LN-CUSTOMER-CANCEL-'.strtoupper(bin2hex(random_bytes(4))),
            'network' => 'testnet4',
            'direction' => LightningPayment::DIRECTION_OUTGOING,
            'payment_hash' => bin2hex(random_bytes(32)),
            'payment_request' => 'lntb-customer-cancel-test-invoice',
            'amount_sats' => 10000,
            'amount_msat' => 10000000,
            'fee_limit_sats' => 100,
            'fee_sats' => 0,
            'total_debit_sats' => 0,
            'status' => LightningPayment::STATUS_CANCELLED,
            'expires_at' => now()->addHour(),
            'challenge_expires_at' => now()->addMinutes(5),
            'failure_reason' => 'The outgoing Lightning payment was cancelled before authorization.',
            'metadata' => ['source' => 'user_api'],
        ]);

        $this->mock(LightningWalletService::class, function ($mock) use ($user, $payment) {
            $mock->shouldReceive('cancelOutgoingPayment')->once()->withArgs(function ($owner, $paymentId, $request) use ($user, $payment): bool {
                return $owner->is($user) && $paymentId === $payment->id && $request instanceof \Illuminate\Http\Request;
            })->andReturn($payment);
        });

        $this->withToken($token)->postJson('/api/lightning/payments/'.$payment->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.direction', LightningPayment::DIRECTION_OUTGOING)
            ->assertJsonPath('data.status', LightningPayment::STATUS_CANCELLED);
    }

    public function test_existing_wallet_ownership_relationships_use_the_user_uuid(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $this->assertSame($user->getKey(), $wallet->fresh()->user->getKey());
        $this->assertTrue($user->wallets()->whereKey($wallet->getKey())->exists());
    }


    public function test_two_factor_challenge_locks_after_five_failed_attempts(): void
    {
        $user = User::factory()->create();
        $challenge = \Illuminate\Support\Str::random(64);
        $user->forceFill([
            'two_factor_secret' => (new Google2FA())->generateSecretKey(),
            'two_factor_enabled_at' => now(),
            'two_factor_recovery_codes' => [],
            'api_auth_challenge_hash' => hash('sha256', $challenge),
            'api_auth_challenge_expires_at' => now()->addMinutes(5),
            'api_auth_challenge_attempts' => 0,
        ])->save();

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/auth/two-factor/challenge', [
                'challenge_token' => $challenge,
                'code' => 'not-a-valid-code',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/auth/two-factor/challenge', [
            'challenge_token' => $challenge,
            'code' => 'not-a-valid-code',
        ])->assertTooManyRequests();

        $this->assertNull($user->fresh()->api_auth_challenge_hash);
    }

    public function test_two_factor_recovery_codes_can_be_regenerated(): void
    {
        $user = User::factory()->create();
        $secret = (new Google2FA())->generateSecretKey();
        $plainToken = \Illuminate\Support\Str::random(80);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_enabled_at' => now(),
            'two_factor_recovery_codes' => [],
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $response = $this->withToken($plainToken)->postJson('/api/auth/two-factor/recovery-codes', [
            'current_password' => 'password',
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertOk()->assertJsonCount(10, 'data.recovery_codes');

        $this->assertCount(10, $user->fresh()->two_factor_recovery_codes);
        $this->assertNotEmpty($response->json('data.recovery_codes.0'));
    }

    public function test_two_factor_can_be_disabled_and_revokes_the_api_token(): void
    {
        $user = User::factory()->create();
        $secret = (new Google2FA())->generateSecretKey();
        $plainToken = \Illuminate\Support\Str::random(80);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_enabled_at' => now(),
            'two_factor_recovery_codes' => [],
            'api_token_hash' => hash('sha256', $plainToken),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $this->withToken($plainToken)->postJson('/api/auth/two-factor/disable', [
            'current_password' => 'password',
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasTwoFactorEnabled());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->api_token_hash);
        $this->withToken($plainToken)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_password_change_revokes_the_existing_api_token(): void
    {
        $user = User::factory()->create();
        $plain = \Illuminate\Support\Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plain),
            'api_token_expires_at' => now()->addDay(),
            'api_auth_challenge_hash' => hash('sha256', 'pending-challenge'),
            'api_auth_challenge_expires_at' => now()->addMinutes(5),
            'api_auth_challenge_attempts' => 2,
        ])->save();

        $this->withToken($plain)->postJson('/api/auth/password/change', [
            'current_password' => 'password',
            'password' => 'NewStrongPassword123!',
            'password_confirmation' => 'NewStrongPassword123!',
        ])->assertOk();

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewStrongPassword123!', $user->fresh()->password));
        $this->assertNull($user->fresh()->api_token_hash);
        $this->assertNull($user->fresh()->api_auth_challenge_hash);
        $this->assertNull($user->fresh()->api_auth_challenge_expires_at);
        $this->assertSame(0, (int) $user->fresh()->api_auth_challenge_attempts);
        $this->withToken($plain)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_revokes_the_current_bearer_token(): void
    {
        $user = User::factory()->create();
        $plain = \Illuminate\Support\Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $plain),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        $this->withToken($plain)->postJson('/api/auth/logout')->assertOk();
        $this->withToken($plain)->getJson('/api/auth/me')->assertUnauthorized();
    }
}
