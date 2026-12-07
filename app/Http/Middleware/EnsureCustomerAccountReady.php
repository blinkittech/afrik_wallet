<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerAccountReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'error' => ['code' => 'unauthenticated']], 401);
        }
        if (! $user->hasVerifiedEmail()) {
            return response()->json(['success' => false, 'error' => ['code' => 'email_not_verified', 'message' => 'Verify your email before using wallet services.']], 403);
        }
        if (! $user->hasCompletedProfile()) {
            return response()->json(['success' => false, 'error' => ['code' => 'profile_incomplete', 'message' => 'Complete your profile before using wallet services.']], 403);
        }
        if (! $user->hasTwoFactorEnabled() || ! $user->two_factor_secret) {
            return response()->json(['success' => false, 'error' => ['code' => 'two_factor_required', 'message' => 'Enable Google Authenticator before using wallet services.']], 403);
        }

        return $next($request);
    }
}
