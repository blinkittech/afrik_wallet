<?php

namespace Tests\Feature\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperWebhook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeveloperWebhookManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_and_list_a_webhook_without_revealing_secret_again(): void
    {
        $user = $this->readyUser();
        $token = $this->issueToken($user);

        $response = $this->withToken($token)->postJson('/api/developer/webhooks', [
            'name' => 'Wallet events',
            'url' => 'https://hooks.example.org/afrik',
            'network' => 'test',
            'events' => ['wallet.deposit.confirmed', 'payment.received'],
        ])->assertCreated();

        $secret = $response->json('data.signing_secret');
        $this->assertIsString($secret);
        $this->assertStringStartsWith('whsec_test_', $secret);

        $webhook = DeveloperWebhook::query()->where('developer_account_id', $user->developerAccount->id)->firstOrFail();
        $this->assertSame($secret, $webhook->signing_secret);

        $list = $this->withToken($token)->getJson('/api/developer/webhooks')->assertOk();
        $this->assertArrayNotHasKey('signing_secret', $list->json('data.data.0'));
    }

    public function test_user_can_rotate_and_disable_a_webhook_secret(): void
    {
        $user = $this->readyUser();
        $webhook = $user->developerAccount->webhooks()->create([
            'name' => 'Wallet events',
            'url' => 'https://hooks.example.org/afrik',
            'network' => 'test',
            'signing_secret' => 'whsec_test_oldsecret',
            'events' => ['wallet.deposit.confirmed'],
            'is_active' => true,
        ]);
        $token = $this->issueToken($user);

        $rotation = $this->withToken($token)->postJson("/api/developer/webhooks/{$webhook->id}/rotate-secret")->assertOk();
        $newSecret = $rotation->json('data.signing_secret');
        $this->assertNotSame('whsec_test_oldsecret', $newSecret);
        $this->assertSame($newSecret, $webhook->fresh()->signing_secret);

        $this->withToken($token)->postJson("/api/developer/webhooks/{$webhook->id}/toggle")
            ->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_live_webhook_requires_approved_compliance(): void
    {
        $user = $this->readyUser();
        $this->withToken($this->issueToken($user))->postJson('/api/developer/webhooks', [
            'name' => 'Live events',
            'url' => 'https://hooks.example.org/live',
            'network' => 'main',
            'events' => ['wallet.deposit.confirmed'],
        ])->assertForbidden()->assertJsonPath('error.code', 'live_compliance_approval_required');
    }

    public function test_local_and_literal_ip_webhook_urls_are_rejected(): void
    {
        $user = $this->readyUser();
        $token = $this->issueToken($user);

        $this->withToken($token)->postJson('/api/developer/webhooks', [
            'name' => 'Unsafe endpoint',
            'url' => 'https://127.0.0.1/hook',
            'network' => 'test',
            'events' => ['wallet.deposit.confirmed'],
        ])->assertUnprocessable()->assertJsonPath('error.code', 'unsafe_webhook_url');
    }

    private function readyUser(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
        ]);
        DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);
        return $user;
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
