<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminRoleController extends Controller
{
    public function index(): JsonResponse
    {
        $roles = AdminRole::query()->withCount('users')->with('permissions:id,slug,name,group_name')
            ->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $roles->map(fn (AdminRole $role) => $this->presentRole($role))->values(),
        ]);
    }

    public function permissions(): JsonResponse
    {
        $permissions = AdminPermission::query()->orderBy('group_name')->orderBy('slug')->get()
            ->groupBy('group_name')
            ->map(fn ($items) => $items->map(fn (AdminPermission $permission) => [
                'slug' => $permission->slug,
                'name' => $permission->name,
                'description' => $permission->description,
            ])->values());

        return response()->json(['success' => true, 'data' => $permissions]);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $roles = $user->adminRoles()->with('permissions:id,slug')->get()->pluck('slug')->values();

        if ($roles->isEmpty() && $user->isAdmin()) {
            $roles = collect(['administrator']);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'is_admin' => (bool) $user->isAdmin(),
                'roles' => $roles,
                'permissions' => $user->adminPermissionSlugs(),
            ],
        ]);
    }

    public function show(string $role): JsonResponse
    {
        $record = AdminRole::query()->withCount('users')->with('permissions:id,slug,name,group_name')
            ->where('slug', $role)->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->presentRole($record)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', 'unique:admin_roles,slug'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'permissions' => ['required', 'array', 'min:1', 'max:50'],
            'permissions.*' => ['required', 'string', 'distinct', 'exists:admin_permissions,slug'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $this->assertSafePermissions($data['permissions']);

        $role = DB::transaction(function () use ($request, $data): AdminRole {
            $role = AdminRole::query()->create([
                'slug' => $data['slug'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
            ]);
            $role->permissions()->sync(AdminPermission::query()->whereIn('slug', $data['permissions'])->pluck('id'));
            $this->audit($request, 'admin.role.created', 'Administrator role created.', [
                'role' => $role->slug,
                'permissions' => $data['permissions'],
                'reason' => $data['reason'],
            ]);

            return $role->load('permissions:id,slug,name,group_name');
        });

        return response()->json(['success' => true, 'data' => $this->presentRole($role)], 201);
    }

    public function update(Request $request, string $role): JsonResponse
    {
        $record = AdminRole::query()->where('slug', $role)->firstOrFail();
        if ($record->is_system) {
            return $this->error('system_role_immutable', 'Built-in roles cannot be modified.', 409);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'permissions' => ['sometimes', 'required', 'array', 'min:1', 'max:50'],
            'permissions.*' => ['required_with:permissions', 'string', 'distinct', 'exists:admin_permissions,slug'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        if (array_key_exists('permissions', $data)) {
            $this->assertSafePermissions($data['permissions']);
        }

        DB::transaction(function () use ($request, $record, $data): void {
            $before = $record->permissions()->pluck('slug')->all();
            $record->fill(collect($data)->only(['name', 'description'])->all())->save();
            if (array_key_exists('permissions', $data)) {
                $record->permissions()->sync(AdminPermission::query()->whereIn('slug', $data['permissions'])->pluck('id'));
            }
            $this->audit($request, 'admin.role.updated', 'Administrator role updated.', [
                'role' => $record->slug,
                'permissions_before' => $before,
                'permissions_after' => $data['permissions'] ?? $before,
                'reason' => $data['reason'],
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => $this->presentRole($record->fresh()->load('permissions:id,slug,name,group_name')),
        ]);
    }

    public function destroy(Request $request, string $role): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        $record = AdminRole::query()->where('slug', $role)->firstOrFail();
        if ($record->is_system) {
            return $this->error('system_role_immutable', 'Built-in roles cannot be deleted.', 409);
        }
        if ($record->users()->exists()) {
            return $this->error('role_in_use', 'Remove this role from all users before deleting it.', 409);
        }

        DB::transaction(function () use ($request, $record, $data): void {
            $slug = $record->slug;
            $record->delete();
            $this->audit($request, 'admin.role.deleted', 'Administrator role deleted.', [
                'role' => $slug,
                'reason' => $data['reason'],
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Role deleted.']);
    }

    public function userRoles(string $user): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        $record = User::query()->whereKey($user)->with('adminRoles.permissions:id,slug,name')->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => [
                'user_uuid' => $record->getKey(),
                'is_admin' => $record->isAdmin(),
                'roles' => $record->adminRoles->isNotEmpty()
                    ? $record->adminRoles->map(fn (AdminRole $role) => [
                        'slug' => $role->slug,
                        'name' => $role->name,
                        'is_system' => $role->is_system,
                        'permissions' => $role->permissions->pluck('slug')->values(),
                    ])->values()
                    : ($record->isAdmin() ? [['slug' => 'administrator', 'name' => 'Administrator (legacy compatibility)', 'is_system' => true]] : []),
                'effective_permissions' => $record->adminPermissionSlugs(),
            ],
        ]);
    }

    public function syncUserRoles(Request $request, string $user): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        $data = $request->validate([
            'roles' => ['present', 'array', 'max:20'],
            'roles.*' => ['required', 'string', 'distinct', 'exists:admin_roles,slug'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $actor = $request->user();
        if (in_array('super_admin', $data['roles'], true) && ! $actor->hasAdminRole('super_admin')) {
            return $this->error('super_admin_assignment_forbidden', 'Only a super administrator can assign the super_admin role.', 403);
        }

        $result = DB::transaction(function () use ($request, $user, $data, $actor) {
            // Use the same administrator lock order as account-status changes so
            // concurrent role changes cannot race the last-admin safeguard.
            User::query()
                ->where('is_admin', true)
                ->orderBy('uuid')
                ->lockForUpdate()
                ->get(['uuid']);

            $target = User::query()->whereKey($user)->lockForUpdate()->firstOrFail();
            $before = $target->adminRoles()->pluck('slug')->all();
            $requested = array_values($data['roles']);

            if ($requested !== [] && (! $target->hasVerifiedEmail() || ! $target->hasCompletedProfile() || ! $target->hasTwoFactorEnabled())) {
                throw ValidationException::withMessages([
                    'user' => 'The target user must have verified email, completed profile, and enabled 2FA before administrator roles can be assigned.',
                ]);
            }

            $removesSuperAdmin = in_array('super_admin', $before, true) && ! in_array('super_admin', $requested, true);
            if ($removesSuperAdmin) {
                if ((string) $actor->getKey() === (string) $target->getKey()) {
                    return ['error' => 'A super administrator cannot remove their own super_admin role through this API.'];
                }

                $otherSuperAdmins = User::query()
                    ->whereHas('adminRoles', fn ($query) => $query->where('slug', 'super_admin'))
                    ->where('uuid', '<>', $target->getKey())
                    ->lockForUpdate()
                    ->pluck('uuid');

                if ($otherSuperAdmins->isEmpty()) {
                    return ['error' => 'The last super administrator cannot be removed.'];
                }
            }

            $roleIds = AdminRole::query()->whereIn('slug', $requested)->pluck('id');
            $target->adminRoles()->sync($roleIds);
            $target->forceFill(['is_admin' => $requested !== []])->save();

            $this->audit($request, 'admin.user.roles_updated', 'Administrator roles updated for user.', [
                'target_user_uuid' => $target->getKey(),
                'roles_before' => $before,
                'roles_after' => $requested,
                'reason' => $data['reason'],
            ]);

            return ['user' => $target->fresh()->load('adminRoles.permissions:id,slug')];
        });

        if (isset($result['error'])) {
            return $this->error('role_assignment_conflict', $result['error'], 409);
        }

        /** @var User $updated */
        $updated = $result['user'];
        return response()->json([
            'success' => true,
            'data' => [
                'user_uuid' => $updated->getKey(),
                'is_admin' => $updated->isAdmin(),
                'roles' => $updated->adminRoles->pluck('slug')->values(),
                'permissions' => $updated->adminPermissionSlugs(),
            ],
        ]);
    }

    private function assertSafePermissions(array $permissions): void
    {
        if (in_array('roles.manage', $permissions, true)) {
            throw ValidationException::withMessages([
                'permissions' => 'The roles.manage permission is reserved exclusively for the built-in super_admin role.',
            ]);
        }
    }

    private function presentRole(AdminRole $role): array
    {
        return [
            'slug' => $role->slug,
            'name' => $role->name,
            'description' => $role->description,
            'is_system' => (bool) $role->is_system,
            'users_count' => $role->users_count ?? $role->users()->count(),
            'permissions' => $role->permissions->map(fn (AdminPermission $permission) => [
                'slug' => $permission->slug,
                'name' => $permission->name,
                'group' => $permission->group_name,
            ])->values(),
        ];
    }

    private function audit(Request $request, string $event, string $description, array $metadata): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()?->getKey(),
            'event' => $event,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'metadata' => $metadata,
        ]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => ['code' => $code, 'message' => $message],
        ], $status);
    }
}
