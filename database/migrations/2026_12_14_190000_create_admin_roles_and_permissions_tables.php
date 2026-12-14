<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('admin_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('name', 150);
            $table->string('group_name', 80);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('admin_role_permission', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('admin_permissions')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('admin_user_role', function (Blueprint $table): void {
            $table->id();
            $table->uuid('user_uuid');
            $table->foreignId('role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->timestamps();
            $table->foreign('user_uuid')->references('uuid')->on('users')->cascadeOnDelete();
            $table->unique(['user_uuid', 'role_id']);
            $table->index('user_uuid');
        });

        $now = now();
        $permissions = [
            'dashboard.read' => ['View administrator dashboard', 'dashboard'],
            'users.read' => ['Read user accounts', 'users'],
            'activity_logs.read' => ['Read activity logs', 'audit'],
            'ip_blocks.read' => ['Read IP blocks', 'security'],
            'ip_blocks.manage' => ['Create, toggle and remove IP blocks', 'security'],
            'kyc.read' => ['Read customer KYC applications', 'compliance'],
            'kyc.review' => ['Review customer KYC applications and documents', 'compliance'],
            'developer_compliance.read' => ['Read Developer live-access applications', 'compliance'],
            'developer_compliance.review' => ['Review Developer live-access applications', 'compliance'],
            'payouts.read' => ['Read canonical payout transactions', 'payouts'],
            'payouts.operate' => ['Perform audited payout operator actions', 'payouts'],
            'providers.read' => ['Read payout provider configuration', 'providers'],
            'providers.manage' => ['Change approved payout provider configuration', 'providers'],
            'settings.read' => ['Read runtime settings', 'settings'],
            'settings.manage' => ['Update allowlisted runtime settings', 'settings'],
            'payout_policy.read' => ['Read country payout policies', 'compliance'],
            'payout_policy.manage' => ['Update country payout policies', 'compliance'],
            'payout_risk.read' => ['Read payout risk assessments', 'compliance'],
            'payout_risk.review' => ['Decide payout risk assessments', 'compliance'],
            'system.health.read' => ['Read system health', 'operations'],
            'system.diagnostics.run' => ['Run read-only system diagnostics', 'operations'],
            'roles.read' => ['Read administrator roles and permissions', 'access_control'],
            'roles.manage' => ['Create roles and manage role assignments', 'access_control'],
        ];

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('admin_permissions')->insert([
                'slug' => $slug,
                'name' => $name,
                'group_name' => $group,
                'description' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleDefinitions = [
            'super_admin' => ['Super Administrator', 'Full administrator access, including role management.', true, array_keys($permissions)],
            'administrator' => ['Administrator', 'Broad operational administrator access, excluding role management.', true, array_values(array_diff(array_keys($permissions), ['roles.manage']))],
            'operations' => ['Operations', 'Payout operations, provider visibility and operational diagnostics.', true, [
                'dashboard.read', 'payouts.read', 'payouts.operate', 'providers.read',
                'system.health.read', 'system.diagnostics.run', 'settings.read', 'activity_logs.read',
            ]],
            'compliance_officer' => ['Compliance Officer', 'Customer and Developer compliance reviews and payout risk decisions.', true, [
                'dashboard.read', 'users.read', 'kyc.read', 'kyc.review',
                'developer_compliance.read', 'developer_compliance.review',
                'payout_policy.read', 'payout_policy.manage', 'payout_risk.read',
                'payout_risk.review', 'activity_logs.read',
            ]],
            'support' => ['Support', 'Read-only customer and payout support access.', true, [
                'dashboard.read', 'users.read', 'payouts.read', 'activity_logs.read',
                'system.health.read',
            ]],
            'auditor' => ['Auditor', 'Read-only access to operational, payout and compliance records.', true, [
                'dashboard.read', 'users.read', 'activity_logs.read', 'payouts.read',
                'providers.read', 'settings.read', 'payout_policy.read', 'payout_risk.read',
                'kyc.read', 'developer_compliance.read', 'system.health.read', 'ip_blocks.read',
            ]],
        ];

        foreach ($roleDefinitions as $slug => [$name, $description, $isSystem, $rolePermissions]) {
            $roleId = DB::table('admin_roles')->insertGetId([
                'slug' => $slug,
                'name' => $name,
                'description' => $description,
                'is_system' => $isSystem,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $permissionIds = DB::table('admin_permissions')
                ->whereIn('slug', $rolePermissions)
                ->pluck('id');

            foreach ($permissionIds as $permissionId) {
                DB::table('admin_role_permission')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Preserve access for existing administrators. They receive the
        // administrator role, not super_admin. Elevation to super_admin is
        // a separate, explicit CLI operation.
        $administratorRoleId = DB::table('admin_roles')->where('slug', 'administrator')->value('id');
        if ($administratorRoleId && Schema::hasColumn('users', 'is_admin')) {
            DB::table('users')->where('is_admin', true)->select('uuid')->orderBy('uuid')->chunk(500, function ($users) use ($administratorRoleId, $now): void {
                foreach ($users as $user) {
                    DB::table('admin_user_role')->insertOrIgnore([
                        'user_uuid' => $user->uuid,
                        'role_id' => $administratorRoleId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_user_role');
        Schema::dropIfExists('admin_role_permission');
        Schema::dropIfExists('admin_permissions');
        Schema::dropIfExists('admin_roles');
    }
};
