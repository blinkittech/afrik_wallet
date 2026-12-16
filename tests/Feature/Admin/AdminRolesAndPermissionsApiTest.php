<?php

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRolesAndPermissionsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_read_role_and_permission_catalogues(): void
    {
        $admin = $this->readyUser(true);
        $response = $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/roles')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotEmpty($response->json('data'));
        $this->assertNotEmpty($response->json('data.0.permissions'));

        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/permissions')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_operations_role_can_access_operations_but_not_user_administration(): void
    {
        $admin = $this->readyUser(true);
        $role = AdminRole::query()->where('slug', 'operations')->firstOrFail();
        $admin->adminRoles()->sync([$role->getKey()]);

        $token = $this->issueToken($admin);

        $this->withToken($token)->getJson('/api/admin/settings')->assertOk();
        $this->withToken($token)->getJson('/api/admin/users')->assertForbidden()
            ->assertJsonPath('error.code', 'admin_permission_required');
    }

    public function test_only_super_admin_can_assign_roles_and_assignment_is_audited(): void
    {
        $superAdmin = $this->readyUser(true);
        $superRole = AdminRole::query()->where('slug', 'super_admin')->firstOrFail();
        $superAdmin->adminRoles()->sync([$superRole->getKey()]);
        $target = $this->readyUser(false);

        $response = $this->withToken($this->issueToken($superAdmin))
            ->putJson('/api/admin/users/'.$target->getKey().'/roles', [
                'roles' => ['support'],
                'reason' => 'Grant customer support access for assigned duties.',
            ])
            ->assertOk()
            ->assertJsonPath('data.is_admin', true)
            ->assertJsonPath('data.roles.0', 'support');

        $this->assertDatabaseHas('admin_user_role', [
            'user_uuid' => $target->getKey(),
            'role_id' => AdminRole::query()->where('slug', 'support')->value('id'),
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->getKey(),
            'event' => 'admin.user.roles_updated',
        ]);
    }

    public function test_regular_administrator_cannot_manage_roles(): void
    {
        $admin = $this->readyUser(true);
        $target = $this->readyUser(false);

        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/users/'.$target->getKey().'/roles', [
                'roles' => ['support'],
                'reason' => 'Attempt role assignment without elevated privilege.',
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'admin_permission_required');
    }

    public function test_custom_role_cannot_receive_super_admin_permission(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->withToken($this->issueToken($superAdmin))
            ->postJson('/api/admin/roles', [
                'slug' => 'restricted_custom',
                'name' => 'Restricted Custom',
                'permissions' => ['users.read', 'roles.manage'],
                'reason' => 'Create a role for restricted administrative access.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('admin_roles', ['slug' => 'restricted_custom']);
    }

    public function test_last_super_admin_cannot_remove_own_super_admin_role(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);

        $this->withToken($this->issueToken($superAdmin))
            ->putJson('/api/admin/users/'.$superAdmin->getKey().'/roles', [
                'roles' => ['administrator'],
                'reason' => 'Attempt to remove the last super administrator.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'role_assignment_conflict');

        $this->assertTrue($superAdmin->fresh()->hasAdminRole('super_admin'));
    }

    public function test_cli_can_promote_and_revoke_roles_without_http_escalation(): void
    {
        $user = $this->readyUser(false);

        $this->artisan('afrik:admin:role', [
            'user_uuid' => $user->getKey(),
            'role_slug' => 'super_admin',
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($user->fresh()->isAdmin());
        $this->assertTrue($user->fresh()->hasAdminRole('super_admin'));

        $this->artisan('afrik:admin:role', [
            'user_uuid' => $user->getKey(),
            'role_slug' => 'super_admin',
            '--revoke' => true,
            '--force' => true,
        ])->assertExitCode(1);

        $this->assertTrue($user->fresh()->hasAdminRole('super_admin'));
    }

    public function test_super_admin_can_create_assign_and_delete_unused_custom_role(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $target = $this->readyUser(false);
        $token = $this->issueToken($superAdmin);

        $this->withToken($token)->postJson('/api/admin/roles', [
            'slug' => 'regional_support',
            'name' => 'Regional Support',
            'description' => 'Read-only regional support role.',
            'permissions' => ['users.read', 'payouts.read'],
            'reason' => 'Create a regional support role with least privilege.',
        ])->assertCreated()->assertJsonPath('data.slug', 'regional_support');

        $this->withToken($token)->putJson('/api/admin/users/'.$target->getKey().'/roles', [
            'roles' => ['regional_support'],
            'reason' => 'Assign regional support duties to this account.',
        ])->assertOk();

        $this->withToken($token)->deleteJson('/api/admin/roles/regional_support', [
            'reason' => 'Delete the custom role after reassignment.',
        ])->assertStatus(409)->assertJsonPath('error.code', 'role_in_use');

        $this->withToken($token)->putJson('/api/admin/users/'.$target->getKey().'/roles', [
            'roles' => [],
            'reason' => 'Remove the regional support role from this account.',
        ])->assertOk()->assertJsonPath('data.is_admin', false);

        $this->withToken($token)->deleteJson('/api/admin/roles/regional_support', [
            'reason' => 'Delete the unused custom role after access review.',
        ])->assertOk();

        $this->assertDatabaseMissing('admin_roles', ['slug' => 'regional_support']);
    }

    public function test_non_admin_cannot_access_role_catalogue(): void
    {
        $user = $this->readyUser(false);
        $this->withToken($this->issueToken($user))->getJson('/api/admin/roles')->assertForbidden();
    }


    public function test_admin_can_list_and_view_administrator_accounts(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $ordinaryUser = $this->readyUser(false);
        $token = $this->issueToken($superAdmin);

        $list = $this->withToken($token)
            ->getJson('/api/admin/users?admin=yes')
            ->assertOk();

        $adminUuids = collect($list->json('data.data'))->pluck('uuid')->all();
        $this->assertContains($superAdmin->getKey(), $adminUuids);
        $this->assertNotContains($ordinaryUser->getKey(), $adminUuids);

        $this->withToken($token)
            ->getJson('/api/admin/users/'.$superAdmin->getKey())
            ->assertOk()
            ->assertJsonPath('data.is_admin', true)
            ->assertJsonPath('data.admin_roles.0', 'super_admin');
    }

    public function test_admin_activity_can_be_filtered_by_target_account(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $target = $this->readyUser(false);
        $token = $this->issueToken($superAdmin);

        $this->withToken($token)->putJson('/api/admin/users/'.$target->getKey().'/roles', [
            'roles' => ['support'],
            'reason' => 'Grant support access for the assigned customer service duties.',
        ])->assertOk();

        $this->withToken($token)
            ->getJson('/api/admin/activity-logs?target_user_id='.$target->getKey())
            ->assertOk()
            ->assertJsonPath('data.data.0.event', 'admin.user.roles_updated')
            ->assertJsonPath('data.data.0.target_user.uuid', $target->getKey());
    }

    public function test_legacy_cli_grant_command_assigns_and_revokes_administrator_role(): void
    {
        $superAdmin = $this->readyUser(true);
        $superAdmin->adminRoles()->sync([
            AdminRole::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $user = $this->readyUser(false);

        $this->artisan('afrik:admin:grant', [
            'user_uuid' => $user->getKey(),
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($user->fresh()->isAdmin());
        $this->assertTrue($user->fresh()->hasAdminRole('administrator'));
        $grantLog = \App\Models\ActivityLog::query()
            ->where('event', 'admin.privilege.granted')
            ->latest('id')->firstOrFail();
        $this->assertSame([], $grantLog->metadata['roles_before']);
        $this->assertSame(['administrator'], $grantLog->metadata['roles_after']);
        $this->assertFalse($grantLog->metadata['is_admin_before']);
        $this->assertTrue($grantLog->metadata['is_admin_after']);

        $this->withToken($this->issueToken($superAdmin))
            ->getJson('/api/admin/activity-logs?target_user_id='.$user->getKey())
            ->assertOk()
            ->assertJsonPath('data.data.0.target_user.uuid', $user->getKey());

        $this->artisan('afrik:admin:grant', [
            'user_uuid' => $user->getKey(),
            '--revoke' => true,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($user->fresh()->isAdmin());
        $this->assertFalse($user->fresh()->adminRoles()->exists());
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
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();

        return $token;
    }
}
