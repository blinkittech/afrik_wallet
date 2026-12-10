<?php

namespace Tests\Feature\Admin;

use App\Models\IpBlock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_and_inspect_users_without_exposing_security_secrets(): void
    {
        $admin = $this->readyUser(true);
        $user = $this->readyUser(false);
        $user->forceFill([
            'api_token_hash' => hash('sha256', 'hidden-token'),
            'two_factor_secret' => 'ENCRYPTED-SECRET',
            'two_factor_recovery_codes' => ['HASHED-CODE'],
        ])->save();

        $token = $this->issueToken($admin);
        $this->withToken($token)->getJson('/api/admin/users')->assertOk()->assertJsonPath('success', true);
        $response = $this->withToken($token)->getJson('/api/admin/users/'.$user->getKey())->assertOk();

        $this->assertArrayNotHasKey('api_token_hash', $response->json('data'));
        $this->assertArrayNotHasKey('two_factor_secret', $response->json('data'));
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $response->json('data'));
    }

    public function test_admin_can_create_toggle_and_delete_ip_blocks(): void
    {
        $admin = $this->readyUser(true);
        $token = $this->issueToken($admin);

        $created = $this->withToken($token)->postJson('/api/admin/ip-blocks', [
            'ip_address' => '203.0.113.25',
            'reason' => 'Repeated unauthorized requests',
            'duration' => '7_days',
        ])->assertCreated();

        $id = $created->json('data.id');
        $this->assertDatabaseHas('ip_blocks', ['id' => $id, 'blocked_by' => $admin->getKey(), 'is_active' => true]);

        $this->withToken($token)->postJson("/api/admin/ip-blocks/{$id}/toggle")
            ->assertOk()->assertJsonPath('data.is_active', false);

        $this->withToken($token)->deleteJson("/api/admin/ip-blocks/{$id}")->assertOk();
        $this->assertDatabaseMissing('ip_blocks', ['id' => $id]);
    }

    public function test_admin_cannot_block_current_ip_without_explicit_confirmation(): void
    {
        $admin = $this->readyUser(true);
        $token = $this->issueToken($admin);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
            ->withToken($token)
            ->postJson('/api/admin/ip-blocks', [
                'ip_address' => '198.51.100.25',
                'duration' => '24_hours',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'self_block_confirmation_required');

        $this->assertSame(0, IpBlock::query()->count());
    }

    public function test_administrator_capability_can_only_be_bootstrapped_through_the_cli_command(): void
    {
        $user = $this->readyUser(false);

        $this->artisan('afrik:admin:grant', ['user_uuid' => $user->getKey(), '--force' => true])->assertExitCode(0);

        $this->assertTrue($user->fresh()->isAdmin());
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'admin.privilege.granted',
        ]);

        $this->artisan('afrik:admin:grant', ['user_uuid' => $user->getKey(), '--revoke' => true, '--force' => true])->assertExitCode(0);
        $this->assertFalse($user->fresh()->isAdmin());
    }

    public function test_non_admin_cannot_access_administrator_endpoints(): void
    {
        $user = $this->readyUser(false);
        $this->withToken($this->issueToken($user))->getJson('/api/admin/users')->assertForbidden();
    }

    private function readyUser(bool $admin): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => $admin,
        ]);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
