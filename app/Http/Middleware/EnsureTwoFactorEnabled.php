<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->hasTwoFactorEnabled() || ! $user->two_factor_secret) {
            if ($request->expectsJson()) return response()->json(['success' => false, 'error' => ['code' => 'two_factor_required']], 403);
            return redirect()->route('two-factor.setup');
        }
        return $next($request);
    }
}
