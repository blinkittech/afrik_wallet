<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('account_status', 20)->default('active')->after('email_verified_at');
            $table->timestamp('account_status_changed_at')->nullable();
            $table->foreignUuid('account_status_changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('account_status_reason')->nullable();
            $table->index(['account_status', 'created_at'], 'users_account_status_created_idx');
        });

        // Account restrictions are managed separately from KYC verification.
        // Add the permission to the built-in administrator roles without
        // granting it to support, operations or auditor roles.
        $now = now();
        DB::table('admin_permissions')->insertOrIgnore([
            'slug' => 'users.manage',
            'name' => 'Suspend and reactivate customer accounts',
            'group_name' => 'users',
            'description' => 'Change customer account operating status with an audit trail.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('admin_permissions')->where('slug', 'users.manage')->value('id');
        if ($permissionId) {
            $roleIds = DB::table('admin_roles')->whereIn('slug', ['super_admin', 'administrator'])->pluck('id');
            foreach ($roleIds as $roleId) {
                DB::table('admin_role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('admin_permissions')->where('slug', 'users.manage')->value('id');
        if ($permissionId) {
            DB::table('admin_role_permission')->where('permission_id', $permissionId)->delete();
            DB::table('admin_permissions')->where('id', $permissionId)->delete();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_account_status_created_idx');
            $table->dropConstrainedForeignId('account_status_changed_by');
            $table->dropColumn(['account_status', 'account_status_changed_at', 'account_status_reason']);
        });
    }
};
