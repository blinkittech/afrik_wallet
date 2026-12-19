<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $permissions = [
            'ledger.read' => ['Read the global financial ledger and balances', 'finance'],
            'bitcoin.operations.read' => ['Read Bitcoin node and wallet operations', 'operations'],
            'lightning.operations.read' => ['Read Lightning node and channel operations', 'operations'],
        ];

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('admin_permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group_name' => $group, 'description' => $name, 'updated_at' => $now, 'created_at' => $now]
            );
        }

        $roleSlugs = [
            'ledger.read' => ['super_admin', 'administrator', 'operations', 'auditor'],
            'bitcoin.operations.read' => ['super_admin', 'administrator', 'operations', 'auditor'],
            'lightning.operations.read' => ['super_admin', 'administrator', 'operations', 'auditor'],
        ];

        foreach ($roleSlugs as $permissionSlug => $roles) {
            $permissionId = DB::table('admin_permissions')->where('slug', $permissionSlug)->value('id');
            foreach ($roles as $roleSlug) {
                $roleId = DB::table('admin_roles')->where('slug', $roleSlug)->value('id');
                if ($permissionId && $roleId) {
                    DB::table('admin_role_permission')->insertOrIgnore([
                        'role_id' => $roleId,
                        'permission_id' => $permissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $slugs = ['ledger.read', 'bitcoin.operations.read', 'lightning.operations.read'];
        $ids = DB::table('admin_permissions')->whereIn('slug', $slugs)->pluck('id');
        DB::table('admin_role_permission')->whereIn('permission_id', $ids)->delete();
        DB::table('admin_permissions')->whereIn('slug', $slugs)->delete();
    }
};
