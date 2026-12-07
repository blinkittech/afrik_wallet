<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProfileComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompletedProfile()) {
            if ($request->expectsJson()) return response()->json(['success' => false, 'error' => ['code' => 'profile_incomplete']], 403);
            return redirect()->route('profile.complete.show', ['user' => $user?->getKey()]);
        }
        return $next($request);
    }
}
