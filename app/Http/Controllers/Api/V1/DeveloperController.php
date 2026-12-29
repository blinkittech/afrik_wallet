<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeveloperController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $apiKey = $request->attributes->get('developer_api_key');
        $app = $apiKey?->app;

        return response()->json([
            'success' => true,
            'data' => [
                'uuid' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'network' => $apiKey->network,
                'api_key_id' => (int) $apiKey->getKey(),
                'developer_app_id' => $apiKey->developer_app_id,
                'api_key_prefix' => $apiKey->key_prefix,
                'app' => $app ? ['id' => $app->id, 'name' => $app->name, 'status' => $app->status] : null,
                'scopes' => $apiKey->scopes ?? [],
            ],
        ]);
    }
}
