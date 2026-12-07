<?php

namespace App\Http\Middleware;

use App\Models\IpBlock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnsureIpIsNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        /*
         * Keep the CamPay provider webhook available for its own
         * signature and payload verification.
         */
        if (
            $request->isMethod('post') &&
            $request->is('api/webhooks/campay/btc-mobile-money')
        ) {
            return $next($request);
        }
        
        $ip = $request->ip();

        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return $next($request);
        }

        $cacheKey = 'ip_block:' . hash('sha256', $ip);

        $block = Cache::remember(
            $cacheKey,
            now()->addSeconds(30),
            fn () => IpBlock::query()
                ->currentlyActive()
                ->where('ip_address', $ip)
                ->first()
        );

        if (!$block) {
            return $next($request);
        }

        /*
         * Do not rely on cached expiry status. This protects against
         * a block expiring while its cache entry still exists.
         */
        if (!$block->isCurrentlyActive()) {
            Cache::forget($cacheKey);

            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'Access from this IP address has been restricted.',
                'code' => 'IP_BLOCKED',
            ], 403);
        }

        return response()->view('errors.ip-blocked', [
            'reason' => $block->reason,
            'expiresAt' => $block->expires_at,
        ], 403);
    }
}