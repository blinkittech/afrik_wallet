<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePendingAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->session()->get('pending_auth_user_id');
        $user = $userId ? User::query()->find($userId) : null;
        if (! $user) {
            $request->session()->forget(['pending_auth_user_id', 'pending_auth_expires_at']);
            return redirect()->route('login');
        }
        $expires = $request->session()->get('pending_auth_expires_at');
        if (! $expires || now()->greaterThan($expires)) {
            $request->session()->forget(['pending_auth_user_id', 'pending_auth_expires_at']);
            return redirect()->route('login')->withErrors(['email' => 'Your authentication challenge expired. Please sign in again.']);
        }
        $request->attributes->set('pending_auth_user', $user);
        return $next($request);
    }
}
