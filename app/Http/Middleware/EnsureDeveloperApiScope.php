<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDeveloperApiScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $apiKey = $request->attributes->get('developer_api_key');

        if (!$apiKey || !$apiKey->allowsScope($scope)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'insufficient_scope',
                    'message' => 'This API key does not have the required permission.',
                    'required_scope' => $scope,
                ],
            ], 403);
        }

        return $next($request);
    }
}
