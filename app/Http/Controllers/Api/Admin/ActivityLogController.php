<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'event' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'target_user_id' => ['nullable', 'uuid'],
            'ip_address' => ['nullable', 'string', 'max:45'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $query = ActivityLog::query()->with('user:uuid,name,email')->latest('created_at')->latest('id');
        if (! empty($filters['q'])) {
            $term = trim($filters['q']);
            $query->where(fn ($builder) => $builder->where('event', 'ilike', '%'.$term.'%')->orWhere('description', 'ilike', '%'.$term.'%'));
        }
        if (! empty($filters['event'])) $query->where('event', $filters['event']);
        if (! empty($filters['user_id'])) $query->where('user_id', $filters['user_id']);
        if (! empty($filters['target_user_id'])) {
            $targetUserId = $filters['target_user_id'];
            $query->where(function ($builder) use ($targetUserId): void {
                // API role changes use target_user_uuid. CLI bootstrap commands
                // use target_user_id. Support both audit formats.
                $builder->where('metadata->target_user_uuid', $targetUserId)
                    ->orWhere('metadata->target_user_id', $targetUserId);
            });
        }
        if (! empty($filters['ip_address'])) $query->where('ip_address', 'ilike', '%'.trim($filters['ip_address']).'%');
        if (! empty($filters['from'])) $query->whereDate('created_at', '>=', $filters['from']);
        if (! empty($filters['to'])) $query->whereDate('created_at', '<=', $filters['to']);

        $logs = $query->paginate(min(100, max(1, (int) $request->query('per_page', 30))))
            ->through(fn (ActivityLog $log) => $this->present($log));

        return response()->json(['success' => true, 'data' => $logs]);
    }

    public function show(int $activityLog): JsonResponse
    {
        $record = ActivityLog::query()->with('user:uuid,name,email')->whereKey($activityLog)->firstOrFail();
        return response()->json(['success' => true, 'data' => $this->present($record, true)]);
    }

    private function present(ActivityLog $log, bool $includeMetadata = false): array
    {
        $data = [
            'id' => $log->getKey(),
            'user' => $log->user ? ['uuid' => $log->user->getKey(), 'name' => $log->user->name, 'email' => $log->user->email] : null,
            'target_user' => $this->targetUserSummary($log->metadata ?? []),
            'event' => $log->event,
            'description' => $log->description,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
        if ($includeMetadata) $data['metadata'] = $this->redactSensitiveValues($log->metadata ?? []);
        return $data;
    }

    private function targetUserSummary(array $metadata): ?array
    {
        $uuid = $metadata['target_user_uuid'] ?? $metadata['target_user_id'] ?? null;
        if (! is_string($uuid) || ! preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
            return null;
        }

        return [
            'uuid' => $uuid,
            'email' => isset($metadata['target_email']) ? (string) $metadata['target_email'] : null,
        ];
    }

    private function redactSensitiveValues(array $values): array
    {
        $sensitive = [
            'password', 'password_confirmation', 'secret', 'two_factor_secret',
            'recovery_code', 'recovery_codes', 'totp', 'token', 'access_token',
            'refresh_token', 'private_key', 'rpc_password', 'api_key', 'secret_hash',
            'signing_secret', 'secret_key', 'api_secret', 'api_token_hash',
            'api_auth_challenge_hash', 'two_factor_setup_secret', 'authorization',
        ];
        $clean = [];
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                $clean[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $clean[$key] = $this->redactSensitiveValues($value);
            } else {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }
}
