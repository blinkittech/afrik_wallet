<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminUserAccountStatusApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_suspend_and_reactivate_a_customer_account_with_audit_trail(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $token = $this->issueToken($admin);

        $this->withToken($token)->patchJson('/api/admin/users/'.$customer->getKey().'/account-status', [
            'account_status' => 'suspended',
            'reason' => 'Temporary restriction pending compliance investigation.',
        ])->assertOk()->assertJsonPath('data.account_status', 'suspended');

        $this->assertSame('suspended', $customer->fresh()->account_status);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'customer.account_status_changed',
        ]);

        $this->withToken($token)->patchJson('/api/admin/users/'.$customer->getKey().'/account-status', [
            'account_status' => 'active',
            'reason' => 'Compliance review completed and restriction lifted.',
        ])->assertOk()->assertJsonPath('data.account_status', 'active');

        $audit = ActivityLog::query()->where('event', 'customer.account_status_changed')->latest('id')->firstOrFail();
        $this->assertSame('suspended', $audit->metadata['before']);
        $this->assertSame('active', $audit->metadata['after']);
    }

    public function test_admin_cannot_suspend_themselves_but_can_manage_another_administrator(): void
    {
        $admin = $this->admin();
        $token = $this->issueToken($admin);

        $this->withToken($token)->patchJson('/api/admin/users/'.$admin->getKey().'/account-status', [
            'account_status' => 'suspended',
            'reason' => 'Attempt to suspend the current administrator.',
        ])->assertStatus(422);

        $otherAdmin = User::factory()->create(['is_admin' => true]);
        $this->withToken($token)->patchJson('/api/admin/users/'.$otherAdmin->getKey().'/account-status', [
            'account_status' => 'blocked',
            'reason' => 'Block another administrator after a separate review.',
        ])->assertOk()->assertJsonPath('data.account_status', 'blocked');
    }

    public function test_user_without_users_manage_permission_cannot_change_account_status(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $token = $this->issueToken($customer);

        $this->withToken($token)->patchJson('/api/admin/users/'.$admin->getKey().'/account-status', [
            'account_status' => 'suspended',
            'reason' => 'Unauthorized account suspension attempt.',
        ])->assertForbidden();
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => true,
        ]);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
