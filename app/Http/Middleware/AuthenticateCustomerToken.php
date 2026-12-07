<?php

namespace App\Http\Middleware;

use App\Models\CustomerAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCustomerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        if (! is_string($plain) || ! str_contains($plain, '|')) {
            return response()->json(['success' => false, 'error' => ['code' => 'unauthenticated', 'message' => 'A valid customer bearer token is required.']], 401);
        }

        [$id, $secret] = explode('|', $plain, 2);
        if (! ctype_digit($id) || $secret === '') {
            return response()->json(['success' => false, 'error' => ['code' => 'unauthenticated', 'message' => 'The customer token is invalid.']], 401);
        }

        $token = CustomerAccessToken::query()->with('user')->find((int) $id);
        if (! $token || ! $token->isUsable() || ! hash_equals($token->token_hash, hash('sha256', $secret)) || ! $token->user) {
            return response()->json(['success' => false, 'error' => ['code' => 'unauthenticated', 'message' => 'The customer token is invalid or expired.']], 401);
        }

        $request->attributes->set('customer_access_token', $token);
        $request->setUserResolver(fn () => $token->user);
        $token->forceFill(['last_used_at' => now()])->save();

        return $next($request);
    }
}
