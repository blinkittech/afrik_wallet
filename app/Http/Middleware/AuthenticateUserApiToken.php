<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateUserApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        // The request guard caches its resolved user. Reset it at the start of
        // each HTTP request so test clients and long-lived workers never reuse
        // an identity resolved for a previous request.
        Auth::forgetGuards();
        Auth::shouldUse('api');
        $user = Auth::guard('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'unauthenticated',
                    'message' => 'A valid, unexpired bearer token is required.',
                ],
            ], 401);
        }

        $user->forceFill(['api_token_last_used_at' => now()])->save();
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
