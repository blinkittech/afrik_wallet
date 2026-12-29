<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureN9neInternalRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.n9ne_internal.token', '');
        $provided = (string) $request->header('X-N9NE-Internal-Token', '');

        if ($expected === '') {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'internal_integration_unconfigured', 'message' => 'The N9NE internal integration is not configured.'],
            ], 503);
        }

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'unauthorized_internal_request', 'message' => 'The internal integration credential is invalid.'],
            ], 401);
        }

        return $next($request);
    }
}
