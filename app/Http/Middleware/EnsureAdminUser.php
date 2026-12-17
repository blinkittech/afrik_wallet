<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isAdmin() || ! $user->isAccountActive()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'admin_access_required',
                    'message' => 'An active administrator account is required for this operation.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
