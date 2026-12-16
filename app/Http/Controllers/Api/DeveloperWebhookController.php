<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeveloperWebhookController extends Controller
{
    private const SUPPORTED_EVENTS = [
        'wallet.deposit.confirmed',
        'payment.received',
        'wallet.lightning.deposit.confirmed',
        'lightning.payment.succeeded',
        'lightning.payment.failed',
        'payout.authorized',
        'payout.broadcast',
        'payout.confirmed',
        'payout.failed',
        'mobile_money.payout.settled',
        'mobile_money.payout.failed',
    ];

    public function index(Request $request): JsonResponse
    {
        $account = $request->user()->developerAccount;
        if (! $account || ! $account->isActive()) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_required', 'message' => 'An active Developer Mode account is required.']], 403);
        }

        $query = $account->webhooks();
        if ($request->filled('app_id')) {
            $app = $account->apps()->whereKey($request->integer('app_id'))->firstOrFail();
            $query->where('developer_app_id', $app->getKey());
        }
        $webhooks = $query->latest('id')->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (DeveloperWebhook $webhook) => $this->present($webhook));

        return response()->json(['success' => true, 'data' => $webhooks]);
    }

    public function store(Request $request, ActivityLogger $activity): JsonResponse
    {
        $user = $request->user();
        $account = $user->developerAccount;
        if (! $account || ! $account->isActive()) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_required', 'message' => 'An active Developer Mode account is required.']], 403);
        }

        $data = $request->validate([
            'app_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'url:https', 'max:2048'],
            'network' => ['required', Rule::in([DeveloperWebhook::NETWORK_TEST, DeveloperWebhook::NETWORK_LIVE])],
            'events' => ['required', 'array', 'min:1', 'max:'.count(self::SUPPORTED_EVENTS)],
            'events.*' => ['required', 'string', 'distinct', Rule::in(self::SUPPORTED_EVENTS)],
        ]);

        $app = null;
        if (!empty($data['app_id'])) {
            $app = $account->apps()->whereKey($data['app_id'])->firstOrFail();
            if (!$app->isUsable()) {
                return response()->json(['success' => false, 'error' => ['code' => 'developer_app_inactive', 'message' => 'The application is inactive.']], 403);
            }
        }
        if (! $this->isSafeWebhookUrl($data['url'])) {
            return response()->json(['success' => false, 'error' => ['code' => 'unsafe_webhook_url', 'message' => 'Use a public HTTPS endpoint on port 443. Local, literal IP, and private network addresses are not allowed.']], 422);
        }
        if ($data['network'] === DeveloperWebhook::NETWORK_LIVE && ! $account->canUseLiveApi()) {
            return response()->json(['success' => false, 'error' => ['code' => 'live_compliance_approval_required', 'message' => 'Live webhook access requires approved live API access.']], 403);
        }

        $environment = $data['network'] === DeveloperWebhook::NETWORK_LIVE ? 'live' : 'test';
        $secret = 'whsec_'.$environment.'_'.bin2hex(random_bytes(32));
        $webhook = DB::transaction(function () use ($account, $app, $data, $secret, $activity, $user, $request): DeveloperWebhook {
            $webhook = $account->webhooks()->create([
                'developer_account_id' => $account->getKey(),
                'developer_app_id' => $app?->getKey(),
                'name' => $data['name'],
                'url' => $data['url'],
                'network' => $data['network'],
                'signing_secret' => $secret,
                'events' => array_values(array_unique($data['events'])),
                'is_active' => true,
                'signing_secret_rotated_at' => now(),
            ]);

            $activity->log('developer.webhook.created', $user, 'Developer webhook endpoint created.', [
                'webhook_id' => $webhook->getKey(),
                'before' => null,
                'after' => $webhook->only(['name', 'url', 'network', 'events', 'is_active']),
            ], $request);

            return $webhook;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Webhook endpoint created. Copy the signing secret now. It will not be displayed again.',
            'data' => array_merge($this->present($webhook), ['signing_secret' => $secret]),
        ], 201);
    }


    public function update(Request $request, int $webhook, ActivityLogger $activity): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account && $account->isActive(), 403);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        if ($endpoint->isLive() && ! $account->canUseLiveApi()) {
            return response()->json(['success' => false, 'error' => ['code' => 'live_compliance_approval_required', 'message' => 'Approved live access is required to update this endpoint.']], 403);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'url' => ['sometimes', 'required', 'string', 'url:https', 'max:2048'],
            'events' => ['sometimes', 'required', 'array', 'min:1', 'max:'.count(self::SUPPORTED_EVENTS)],
            'events.*' => ['required', 'string', 'distinct', Rule::in(self::SUPPORTED_EVENTS)],
        ]);
        if (isset($data['url']) && ! $this->isSafeWebhookUrl($data['url'])) {
            return response()->json(['success' => false, 'error' => ['code' => 'unsafe_webhook_url', 'message' => 'Use a public HTTPS endpoint on port 443.']], 422);
        }
        DB::transaction(function () use ($endpoint, $data, $request, $activity): void {
            $before = $endpoint->only(['name', 'url', 'events', 'network', 'is_active']);
            $endpoint->fill($data)->save();
            $activity->log('developer.webhook.updated', $request->user(), 'Developer webhook endpoint settings were updated.', [
                'webhook_id' => $endpoint->id, 'app_id' => $endpoint->developer_app_id,
                'before' => $before,
                'after' => $endpoint->only(['name', 'url', 'events', 'network', 'is_active']),
            ], $request);
        }, 3);
        return response()->json(['success' => true, 'data' => $this->present($endpoint->fresh())]);
    }

    public function toggle(Request $request, int $webhook, ActivityLogger $activity): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account, 404);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        if (! $account->isActive()) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_inactive', 'message' => 'Developer Mode is not active.']], 403);
        }

        $newStatus = ! $endpoint->is_active;
        if ($newStatus && $endpoint->developer_app_id !== null) {
            $app = $account->apps()->whereKey($endpoint->developer_app_id)->firstOrFail();
            if (! $app->isUsable()) return response()->json(['success' => false, 'error' => ['code' => 'developer_app_inactive', 'message' => 'Activate the application before enabling its webhook.']], 403);
        }
        if ($newStatus && $endpoint->isLive() && ! $account->canUseLiveApi()) {
            return response()->json(['success' => false, 'error' => ['code' => 'live_compliance_approval_required', 'message' => 'Approved live access is required to enable this endpoint.']], 403);
        }

        DB::transaction(function () use ($endpoint, $newStatus, $activity, $request): void {
            $before = ['is_active' => (bool) $endpoint->is_active];
            $endpoint->forceFill(['is_active' => $newStatus])->save();
            $activity->log($newStatus ? 'developer.webhook.enabled' : 'developer.webhook.disabled', $request->user(), $newStatus ? 'Developer webhook endpoint enabled.' : 'Developer webhook endpoint disabled.', [
                'webhook_id' => $endpoint->getKey(), 'network' => $endpoint->network, 'url' => $endpoint->url,
                'before' => $before, 'after' => ['is_active' => (bool) $endpoint->is_active],
            ], $request);
        }, 3);

        return response()->json(['success' => true, 'data' => $this->present($endpoint->fresh())]);
    }

    public function rotateSecret(Request $request, int $webhook, ActivityLogger $activity): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account, 404);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        if (! $account->isActive()) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_inactive', 'message' => 'Developer Mode is not active.']], 403);
        }
        if ($endpoint->isLive() && ! $account->canUseLiveApi()) {
            return response()->json(['success' => false, 'error' => ['code' => 'live_compliance_approval_required', 'message' => 'Approved live access is required to rotate this signing secret.']], 403);
        }

        $environment = $endpoint->isLive() ? 'live' : 'test';
        $secret = 'whsec_'.$environment.'_'.bin2hex(random_bytes(32));
        DB::transaction(function () use ($endpoint, $secret, $activity, $request): void {
            $beforeRotatedAt = $endpoint->signing_secret_rotated_at?->toIso8601String();
            $endpoint->forceFill(['signing_secret' => $secret, 'signing_secret_rotated_at' => now()])->save();
            $activity->log('developer.webhook.secret_rotated', $request->user(), 'Developer webhook signing secret rotated.', [
                'webhook_id' => $endpoint->getKey(), 'network' => $endpoint->network, 'url' => $endpoint->url,
                'before' => ['signing_secret_rotated_at' => $beforeRotatedAt],
                'after' => ['signing_secret_rotated_at' => $endpoint->signing_secret_rotated_at?->toIso8601String()],
            ], $request);
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Signing secret rotated. Update your integration now.',
            'data' => ['id' => $endpoint->getKey(), 'name' => $endpoint->name, 'signing_secret' => $secret],
        ]);
    }

    public function deliveries(Request $request, int $webhook): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account, 404);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        $deliveries = $endpoint->deliveries()->latest('id')->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (DeveloperWebhookDelivery $delivery) => [
                'id' => $delivery->getKey(),
                'event_id' => $delivery->event_id,
                'event_type' => $delivery->event_type,
                'network' => $delivery->network,
                'status' => $delivery->status,
                'attempts' => $delivery->attempts,
                'max_attempts' => $delivery->max_attempts,
                'webhook_url' => $delivery->webhook_url,
                'last_http_status' => $delivery->last_http_status,
                'last_response_body' => $delivery->last_response_body !== null ? mb_substr($delivery->last_response_body, 0, 2000) : null,
                'last_error' => $delivery->last_error,
                'last_attempt_at' => $delivery->last_attempt_at?->toIso8601String(),
                'next_attempt_at' => $delivery->next_attempt_at?->toIso8601String(),
                'delivered_at' => $delivery->delivered_at?->toIso8601String(),
                'created_at' => $delivery->created_at?->toIso8601String(),
            ]);

        return response()->json(['success' => true, 'data' => $deliveries]);
    }

    public function destroy(Request $request, int $webhook, ActivityLogger $activity): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account, 404);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        DB::transaction(function () use ($endpoint, $request, $activity): void {
            $before = $endpoint->only(['name', 'url', 'network', 'events', 'is_active']);
            $activity->log('developer.webhook.deleted', $request->user(), 'Developer webhook endpoint deleted.', [
                'webhook_id' => $endpoint->getKey(),
                'before' => $before,
                'after' => null,
            ], $request);
            $endpoint->delete();
        }, 3);

        return response()->json(['success' => true, 'message' => 'Webhook endpoint deleted. Existing delivery history is retained.']);
    }


    public function retryDelivery(Request $request, int $webhook, int $delivery, ActivityLogger $activity): JsonResponse
    {
        $account = $request->user()->developerAccount;
        abort_unless($account && $account->isActive(), 403);
        $endpoint = $account->webhooks()->whereKey($webhook)->firstOrFail();
        $this->assertAppScope($request, $endpoint);
        if (! $endpoint->is_active) abort(409, 'Enable the webhook endpoint before retrying a delivery.');
        if ($endpoint->developer_app_id !== null) {
            $app = $account->apps()->whereKey($endpoint->developer_app_id)->firstOrFail();
            abort_unless($app->isUsable(), 409, 'Activate the application before retrying a delivery.');
        }
        $record = $endpoint->deliveries()->whereKey($delivery)->firstOrFail();
        if ($record->status !== DeveloperWebhookDelivery::STATUS_FAILED) {
            return response()->json(['success' => false, 'error' => ['code' => 'delivery_not_retryable', 'message' => 'Only permanently failed deliveries can be manually retried.']], 409);
        }
        DB::transaction(function () use ($record, $endpoint, $request, $activity): void {
            $locked = DeveloperWebhookDelivery::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== DeveloperWebhookDelivery::STATUS_FAILED) {
                abort(409, 'The delivery is no longer eligible for manual retry.');
            }
            $locked->forceFill(['status' => DeveloperWebhookDelivery::STATUS_PENDING, 'attempts' => 0,
                'next_attempt_at' => now(), 'queued_at' => now(), 'last_http_status' => null, 'last_response_body' => null, 'last_attempt_at' => null, 'delivered_at' => null, 'last_error' => null])->save();
            \App\Jobs\DeliverDeveloperWebhookJob::dispatch($locked->id)->afterCommit();
            $activity->log('developer.webhook.delivery_retried', $request->user(), 'A failed webhook delivery was manually retried.', [
                'webhook_id' => $endpoint->id, 'delivery_id' => $locked->id, 'event_id' => $locked->event_id,
            ], $request);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Webhook delivery queued for retry.', 'data' => ['id' => $record->id, 'event_id' => $record->event_id]]);
    }

    private function assertAppScope(Request $request, DeveloperWebhook $endpoint): void
    {
        if ($request->filled('app_id')) {
            $app = $request->user()->developerAccount?->apps()->whereKey($request->integer('app_id'))->firstOrFail();
            abort_unless((int) $endpoint->developer_app_id === (int) $app->id, 404);
        }
    }

    private function present(DeveloperWebhook $webhook): array
    {
        return [
            'id' => $webhook->getKey(),
            'app_id' => $webhook->developer_app_id,
            'name' => $webhook->name,
            'url' => $webhook->url,
            'network' => $webhook->network,
            'events' => $webhook->events,
            'is_active' => $webhook->is_active,
            'signing_secret_rotated_at' => $webhook->signing_secret_rotated_at?->toIso8601String(),
            'last_delivered_at' => $webhook->last_delivered_at?->toIso8601String(),
            'created_at' => $webhook->created_at?->toIso8601String(),
        ];
    }

    private function isSafeWebhookUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        if (! is_array($parts)) return false;
        if (strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
        if (isset($parts['port']) && $parts['port'] !== 443) return false;
        $host = strtolower(rtrim($parts['host'], '.'));
        if (filter_var($host, FILTER_VALIDATE_IP)) return false;
        if (! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/', $host)) return false;
        $blockedHosts = ['localhost', 'localhost.localdomain', 'metadata.google.internal'];
        if (! str_contains($host, '.') || in_array($host, $blockedHosts, true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal') || str_ends_with($host, '.test')
            || str_ends_with($host, '.invalid') || str_ends_with($host, '.example')
            || str_ends_with($host, '.home.arpa')) return false;
        return true;
    }
}
