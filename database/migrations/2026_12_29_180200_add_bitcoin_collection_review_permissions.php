<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_permissions') || ! Schema::hasTable('admin_roles')
            || ! Schema::hasTable('admin_role_permission')) {
            return;
        }

        $now = now();
        $permissions = [
            'bitcoin_collections.read' => 'Read Bitcoin collection sessions and payment reviews',
            'bitcoin_collections.review' => 'Approve late Bitcoin collection payments after operational review',
        ];

        foreach ($permissions as $slug => $name) {
            DB::table('admin_permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'description' => $name, 'group_name' => 'bitcoin_collections', 'created_at' => $now, 'updated_at' => $now],
            );
        }

        $permissionIds = DB::table('admin_permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');
        $roleGrants = [
            'super_admin' => array_keys($permissions),
            'administrator' => array_keys($permissions),
            'operations' => ['bitcoin_collections.read'],
        ];

        foreach ($roleGrants as $roleSlug => $slugs) {
            $role = DB::table('admin_roles')->where('slug', $roleSlug)->first();
            if (! $role) {
                continue;
            }
            foreach ($slugs as $slug) {
                $permissionId = $permissionIds[$slug] ?? null;
                if ($permissionId === null) {
                    continue;
                }
                DB::table('admin_role_permission')->updateOrInsert(
                    ['role_id' => $role->id, 'permission_id' => $permissionId],
                    ['created_at' => $now, 'updated_at' => $now],
                );
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('admin_permissions') || ! Schema::hasTable('admin_role_permission')) {
            return;
        }

        $ids = DB::table('admin_permissions')
            ->whereIn('slug', ['bitcoin_collections.read', 'bitcoin_collections.review'])
            ->pluck('id');
        DB::table('admin_role_permission')->whereIn('permission_id', $ids)->delete();
        DB::table('admin_permissions')->whereIn('id', $ids)->delete();
    }
};
