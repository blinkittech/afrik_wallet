<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\AdminRole;

class GrantAdminAccess extends Command
{
    protected $signature = 'afrik:admin:grant {user_uuid : UUID of the existing user} {--revoke : Remove administrator privileges} {--force : Skip the confirmation prompt}';

    protected $description = 'Grant or revoke administrator capability for an existing user.';

    public function handle(): int
    {
        $user = User::query()->whereKey((string) $this->argument('user_uuid'))->first();
        if (! $user) {
            $this->error('No user exists with that UUID.');
            return self::FAILURE;
        }

        $grant = ! (bool) $this->option('revoke');


        $action = $grant ? 'grant administrator access to' : 'revoke administrator access from';

        if ($grant && (! $user->hasVerifiedEmail() || ! $user->hasCompletedProfile() || ! $user->hasTwoFactorEnabled())) {
            $this->error('The user must verify email, complete the profile, and enable 2FA before administrator access can be granted.');
            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('In production, pass --force after verifying the user UUID and approval.');
            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Are you sure you want to {$action} {$user->email} ({$user->getKey()})?")) {
            $this->warn('No changes made.');
            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($user, $grant): ?string {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $grant && $locked->hasAdminRole('super_admin')) {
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

            if ($grant) {
                $role = AdminRole::query()->where('slug', 'administrator')->firstOrFail();
                $locked->adminRoles()->syncWithoutDetaching([$role->getKey()]);
            } else {
                $locked->adminRoles()->detach();
            }

            $rolesAfter = $locked->adminRoles()->pluck('slug')->all();
            $isAdminAfter = $rolesAfter !== [];
            $locked->forceFill(['is_admin' => $isAdminAfter])->save();
            ActivityLog::query()->create([
                'user_id' => null,
                'event' => $grant ? 'admin.privilege.granted' : 'admin.privilege.revoked',
                'description' => $grant ? 'Administrator capability granted through a controlled CLI operation with the administrator role.' : 'Administrator capability revoked through a controlled CLI operation.',
                'metadata' => [
                    'source' => 'artisan',
                    'operator' => get_current_user(),
                    'target_user_id' => $locked->getKey(),
                    'target_email' => $locked->email,
                    'role' => $grant ? 'administrator' : null,
                    'roles_before' => $rolesBefore,
                    'roles_after' => $rolesAfter,
                    'is_admin_before' => $isAdminBefore,
                    'is_admin_after' => $isAdminAfter,
                ],
            ]);

            return null;
        });

        if ($result !== null) {
            $this->error($result);
            return self::FAILURE;
        }

        $this->info($grant ? 'Administrator capability granted.' : 'Administrator capability revoked.');
        return self::SUCCESS;
    }
}
