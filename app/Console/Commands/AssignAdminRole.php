<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\AdminRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AssignAdminRole extends Command
{
    protected $signature = 'afrik:admin:role
        {user_uuid : UUID of the existing user}
        {role_slug : Built-in or custom administrator role}
        {--revoke : Remove this role}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Assign or revoke an administrator role through a controlled CLI operation.';

    public function handle(): int
    {
        $user = User::query()->whereKey((string) $this->argument('user_uuid'))->first();
        $role = AdminRole::query()->where('slug', (string) $this->argument('role_slug'))->first();

        if (! $user || ! $role) {
            $this->error('The user UUID or role slug does not exist.');
            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');
        if (! $revoke && (! $user->hasVerifiedEmail() || ! $user->hasCompletedProfile() || ! $user->hasTwoFactorEnabled())) {
            $this->error('The target user must verify email, complete the profile, and enable 2FA before receiving an administrator role.');
            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('In production, pass --force only after independently verifying the user UUID and approval.');
            return self::FAILURE;
        }

        $action = $revoke ? 'revoke' : 'assign';
        if (! $this->option('force') && ! $this->confirm("Are you sure you want to {$action} role {$role->slug} for {$user->email} ({$user->getKey()})?")) {
            $this->warn('No changes made.');
            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($user, $role, $revoke): ?string {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($revoke && $role->slug === 'super_admin' && $locked->adminRoles()->where('slug', 'super_admin')->exists()) {
                $otherSuperAdmins = User::query()
                    ->whereHas('adminRoles', fn ($query) => $query->where('slug', 'super_admin'))
                    ->where('uuid', '<>', $locked->getKey())
                    ->lockForUpdate()
                    ->pluck('uuid');

                if ($otherSuperAdmins->isEmpty()) {
                    return 'Cannot revoke the last super administrator.';
                }
            }

            $rolesBefore = $locked->adminRoles()->pluck('slug')->all();
            $isAdminBefore = (bool) $locked->is_admin;

            if ($revoke) {
                $locked->adminRoles()->detach($role->getKey());
            } else {
                $locked->adminRoles()->syncWithoutDetaching([$role->getKey()]);
            }

            $rolesAfter = $locked->adminRoles()->pluck('slug')->all();
            $hasRoles = $rolesAfter !== [];
            $locked->forceFill(['is_admin' => $hasRoles])->save();

            ActivityLog::query()->create([
                'user_id' => null,
                'event' => $revoke ? 'admin.role.revoked_cli' : 'admin.role.granted_cli',
                'description' => $revoke ? 'Administrator role revoked through CLI.' : 'Administrator role assigned through CLI.',
                'metadata' => [
                    'source' => 'artisan',
                    'operator' => get_current_user(),
                    'target_user_id' => $locked->getKey(),
                    'target_email' => $locked->email,
                    'role' => $role->slug,
                    'roles_before' => $rolesBefore,
                    'roles_after' => $rolesAfter,
                    'is_admin_before' => $isAdminBefore,
                    'is_admin_after' => $hasRoles,
                ],
            ]);

            return null;
        });

        if ($result !== null) {
            $this->error($result);
            return self::FAILURE;
        }

        $this->info($revoke ? 'Administrator role revoked.' : 'Administrator role assigned.');
        return self::SUCCESS;
    }
}
