<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isAdmin()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'admin_access_required',
                    'message' => 'Administrator access is required for this operation.',
                ],
            ], 403);
        }

        if (! $user->hasAdminPermission($permission)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'admin_permission_required',
                    'message' => 'Your administrator role does not permit this operation.',
                    'permission' => $permission,
                ],
            ], 403);
        }

        return $next($request);
    }
}
