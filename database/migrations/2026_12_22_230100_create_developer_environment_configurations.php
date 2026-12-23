<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('developer_environment_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('environment', 16)->unique();
            $table->boolean('enabled')->default(true);
            $table->foreignUuid('changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('developer_environment_configurations')->insert([
            ['environment' => 'sandbox', 'enabled' => true, 'change_reason' => 'Preserve the existing Testnet4 developer sandbox policy.', 'created_at' => $now, 'updated_at' => $now],
            ['environment' => 'live', 'enabled' => true, 'change_reason' => 'Live key issuance remains separately gated by developer compliance and Mainnet readiness.', 'created_at' => $now, 'updated_at' => $now],
        ]);

        if (Schema::hasTable('admin_permissions')) {
            foreach ([
                ['slug' => 'developer_environments.read', 'name' => 'Read developer environment configuration', 'group_name' => 'developers'],
                ['slug' => 'developer_environments.manage', 'name' => 'Enable or disable developer environments', 'group_name' => 'developers'],
            ] as $permission) {
                DB::table('admin_permissions')->updateOrInsert(['slug' => $permission['slug']], $permission + ['description' => $permission['name'], 'created_at' => $now, 'updated_at' => $now]);
            }
            $role = DB::table('admin_roles')->where('slug', 'super_admin')->first();
            if ($role) {
                $ids = DB::table('admin_permissions')->whereIn('slug', ['developer_environments.read', 'developer_environments.manage'])->pluck('id');
                foreach ($ids as $permissionId) {
                    DB::table('admin_role_permission')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId], ['created_at' => $now, 'updated_at' => $now]);
                }
            }
            foreach (['administrator' => ['developer_environments.read', 'developer_environments.manage'], 'operations' => ['developer_environments.read']] as $roleSlug => $slugs) {
                $role = DB::table('admin_roles')->where('slug', $roleSlug)->first();
                if (! $role) continue;
                $ids = DB::table('admin_permissions')->whereIn('slug', $slugs)->pluck('id');
                foreach ($ids as $permissionId) {
                    DB::table('admin_role_permission')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId], ['created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_role_permission') && Schema::hasTable('admin_permissions')) {
            $ids = DB::table('admin_permissions')->whereIn('slug', ['developer_environments.read', 'developer_environments.manage'])->pluck('id');
            DB::table('admin_role_permission')->whereIn('permission_id', $ids)->delete();
            DB::table('admin_permissions')->whereIn('id', $ids)->delete();
        }
        Schema::dropIfExists('developer_environment_configurations');
    }
};
