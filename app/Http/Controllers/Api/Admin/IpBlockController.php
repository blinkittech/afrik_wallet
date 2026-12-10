<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\IpBlock;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class IpBlockController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'expired'])],
        ]);

        $query = IpBlock::query()->with('blockedBy:id,name,email')->latest('id');
        if (! empty($filters['q'])) {
            $term = trim($filters['q']);
            $query->where(fn ($builder) => $builder->where('ip_address', 'ilike', '%'.$term.'%')->orWhere('reason', 'ilike', '%'.$term.'%'));
        }
        if (($filters['status'] ?? null) === 'active') {
            $query->currentlyActive();
        } elseif (($filters['status'] ?? null) === 'inactive') {
            $query->where('is_active', false);
        } elseif (($filters['status'] ?? null) === 'expired') {
            $query->where('is_active', true)->whereNotNull('expires_at')->where('expires_at', '<=', now());
        }

        $blocks = $query->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (IpBlock $block) => $this->present($block));

        return response()->json([
            'success' => true,
            'data' => $blocks,
            'stats' => [
                'active' => IpBlock::currentlyActive()->count(),
                'inactive' => IpBlock::query()->where('is_active', false)->count(),
                'expired' => IpBlock::query()->where('is_active', true)->whereNotNull('expires_at')->where('expires_at', '<=', now())->count(),
            ],
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'ip_address' => ['required', 'string', 'ip', 'max:45', 'unique:ip_blocks,ip_address'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'duration' => ['required', Rule::in(['permanent', '24_hours', '7_days', '30_days'])],
            'confirm_self_block' => ['sometimes', 'boolean'],
        ]);

        $ip = $data['ip_address'];
        if ($request->ip() && $ip === $request->ip() && ! $request->boolean('confirm_self_block')) {
            return response()->json(['success' => false, 'error' => ['code' => 'self_block_confirmation_required', 'message' => 'You are blocking your current IP address. Confirm this action explicitly.']], 409);
        }

        $expiresAt = match ($data['duration']) {
            '24_hours' => now()->addHours(24),
            '7_days' => now()->addDays(7),
            '30_days' => now()->addDays(30),
            default => null,
        };

        $block = IpBlock::query()->create([
            'ip_address' => $ip,
            'reason' => $data['reason'] ?? null,
            'blocked_by' => $request->user()->getKey(),
            'expires_at' => $expiresAt,
            'is_active' => true,
        ]);
        Cache::forget($this->cacheKey($ip));

        $activity->log('ip_block.created', $request->user(), 'Blocked an IP address.', [
            'ip_block_id' => $block->getKey(), 'blocked_ip' => $ip,
            'reason' => $block->reason, 'expires_at' => $expiresAt?->toIso8601String(),
        ], $request);

        return response()->json(['success' => true, 'message' => 'IP address blocked.', 'data' => $this->present($block->load('blockedBy'))], 201);
    }

    public function toggle(Request $request, int $ipBlock, ActivityLogger $activity): JsonResponse
    {
        $block = IpBlock::query()->whereKey($ipBlock)->firstOrFail();
        if (! $block->is_active && $block->expires_at?->isPast()) {
            return response()->json(['success' => false, 'error' => ['code' => 'ip_block_expired', 'message' => 'This block has expired. Delete the expired record before creating a new block for this address.']], 409);
        }

        $block->forceFill(['is_active' => ! $block->is_active])->save();
        Cache::forget($this->cacheKey($block->ip_address));

        $event = $block->is_active ? 'ip_block.reactivated' : 'ip_block.deactivated';
        $activity->log($event, $request->user(), $block->is_active ? 'Reactivated an IP block.' : 'Deactivated an IP block.', [
            'ip_block_id' => $block->getKey(), 'blocked_ip' => $block->ip_address,
        ], $request);

        return response()->json(['success' => true, 'data' => $this->present($block->fresh('blockedBy'))]);
    }

    public function destroy(Request $request, int $ipBlock, ActivityLogger $activity): JsonResponse
    {
        $block = IpBlock::query()->whereKey($ipBlock)->firstOrFail();
        $ip = $block->ip_address;
        $id = $block->getKey();
        $block->delete();
        Cache::forget($this->cacheKey($ip));

        $activity->log('ip_block.deleted', $request->user(), 'Deleted an IP block.', ['ip_block_id' => $id, 'blocked_ip' => $ip], $request);
        return response()->json(['success' => true, 'message' => 'IP block deleted.']);
    }

    private function present(IpBlock $block): array
    {
        return [
            'id' => $block->getKey(),
            'ip_address' => $block->ip_address,
            'reason' => $block->reason,
            'blocked_by' => $block->blockedBy ? ['id' => $block->blockedBy->getKey(), 'name' => $block->blockedBy->name, 'email' => $block->blockedBy->email] : null,
            'expires_at' => $block->expires_at?->toIso8601String(),
            'is_active' => $block->is_active,
            'currently_active' => $block->isCurrentlyActive(),
            'created_at' => $block->created_at?->toIso8601String(),
        ];
    }

    private function cacheKey(string $ip): string
    {
        return 'ip_block:'.hash('sha256', $ip);
    }
}
