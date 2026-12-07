<?php

namespace App\Http\Middleware;

use App\Models\DeveloperApiRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class LogDeveloperApiRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $status = $exception instanceof ValidationException
                ? $exception->status
                : ($exception instanceof HttpExceptionInterface
                    ? $exception->getStatusCode()
                    : 500);

            $this->record($request, $status, $startedAt);
            throw $exception;
        }

        $requestId = $this->record(
            $request,
            $response->getStatusCode(),
            $startedAt
        );

        if ($requestId) {
            $response->headers->set('X-Request-ID', $requestId);
        }

        return $response;
    }

    private function record(Request $request, int $statusCode, float $startedAt): ?string
    {
        $apiKey = $request->attributes->get('developer_api_key');
        $requestId = $request->attributes->get('developer_api_request_id');

        if (!$apiKey || !$requestId) {
            return null;
        }

        try {
            DeveloperApiRequest::query()->create([
                'user_id' => $apiKey->user_id,
                'api_key_id' => $apiKey->id,
                'request_id' => $requestId,
                'method' => strtoupper($request->method()),
                'route' => $request->route()?->uri() ?? 'unknown',
                'status_code' => $statusCode,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // API observability must never break an otherwise valid API response.
            Log::warning('AFRIK developer API request logging failed.', [
                'api_key_id' => $apiKey->id,
                'exception' => $exception::class,
            ]);
        }

        return $requestId;
    }

}
