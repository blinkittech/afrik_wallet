<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserAccountReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'error' => ['code' => 'unauthenticated', 'message' => 'Authentication is required.']], 401);
        }
        if (! $user->hasVerifiedEmail()) {
            return response()->json(['success' => false, 'error' => ['code' => 'email_verification_required', 'message' => 'Verify your email address before using wallet services.']], 403);
        }
        if (! $user->hasCompletedProfile()) {
            return response()->json(['success' => false, 'error' => ['code' => 'profile_completion_required', 'message' => 'Complete your profile before using wallet services.']], 403);
        }
        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_required', 'message' => 'Enable two-factor authentication before using wallet services.']], 403);
        }
        return $next($request);
    }
}
