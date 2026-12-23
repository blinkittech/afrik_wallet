<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperApiScopeCatalog;
use App\Services\Developer\DeveloperEnvironmentConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeveloperAccountController extends Controller
{

    public function show(Request $request, DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        $account = DeveloperAccount::query()
            ->where('user_id', $request->user()->getKey())
            ->with('latestApplication')
            ->first();

        if (! $account) {
            return response()->json(['success' => true, 'data' => ['developer_mode_active' => false, 'account' => null, 'environments' => [$environments->status('sandbox'), $environments->status('live')]]]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'developer_mode_active' => $account->isActive(),
                'account' => $this->presentAccount($account),
                'environments' => [$environments->status('sandbox'), $environments->status('live')],
                'latest_application' => $account->latestApplication ? $this->presentApplication($account->latestApplication) : null,
            ],
        ]);
    }

    public function activate(Request $request, ActivityLogger $activity, DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        $user = $request->user();
        $activation = DB::transaction(function () use ($user, $activity, $request): array {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $account = DeveloperAccount::query()->firstOrCreate(
                ['user_id' => $lockedUser->getKey()],
                [
                    'status' => DeveloperAccount::STATUS_ACTIVE,
                    'activated_at' => now(),
                    'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
                ]
            );

            if ($account->isSuspended()) {
                throw ValidationException::withMessages(['developer_mode' => 'Your Developer Mode account is suspended. Contact support.']);
            }

            $created = (bool) $account->wasRecentlyCreated;
            if ($created) {
                $activity->log('developer.account.activated', $user, 'Developer Mode was activated through the API.', [
                    'developer_account_id' => $account->getKey(),
                    'before' => null,
                    'after' => ['status' => $account->status, 'live_access_status' => $account->live_access_status],
                ], $request);
            }

            return ['account' => $account, 'created' => $created];
        }, 3);
        $account = $activation['account'];

        return response()->json([
            'success' => true,
            'message' => 'Developer Mode is active. Sandbox access is available. Live access requires a separate compliance application and administrator approval.',
            'data' => $this->presentAccount($account) + ['environments' => [$environments->status('sandbox'), $environments->status('live')]],
        ], $activation['created'] ? 201 : 200);
    }

    public function keys(Request $request, DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        $keys = DeveloperApiKey::query()
            ->where('user_id', $request->user()->getKey())
            ->latest('id')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (DeveloperApiKey $key) => $this->presentKey($key, $environments));

        return response()->json(['success' => true, 'data' => $keys]);
    }

    public function createKey(Request $request, ActivityLogger $activity, DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scopes' => ['required', 'array', 'min:1', 'max:20'],
            'scopes.*' => ['required', 'string', Rule::in(DeveloperApiScopeCatalog::keys())],
            'expires_in_days' => ['required', 'integer', Rule::in([90, 365])],
        ]);

        $user = $request->user();
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->first();
        if (! $account || ! $account->isActive()) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_required', 'message' => 'Activate Developer Mode before creating API keys.']], 403);
        }

        // Legacy key creation is sandbox-only. Live credentials are issued
        // only through an explicit live request after compliance approval.
        $network = 'testnet4';
        if (! $environments->isAvailable('sandbox')) {
            return response()->json(['success' => false, 'error' => ['code' => 'sandbox_environment_unavailable', 'message' => 'The Testnet4 developer sandbox is not configured and enabled.']], 409);
        }

        $environment = 'test';
        $identifier = bin2hex(random_bytes(8));
        $publishableKey = sprintf('afrik_%s_pk_%s', $environment, $identifier);
        $keyPrefix = sprintf('afrik_%s_sk_%s', $environment, $identifier);
        $secret = bin2hex(random_bytes(32));
        $plainSecret = $keyPrefix.'.'.$secret;

        $apiKey = DB::transaction(function () use ($user, $data, $keyPrefix, $publishableKey, $secret, $network, $activity, $request): DeveloperApiKey {
            $apiKey = DeveloperApiKey::query()->create([
                'user_id' => $user->getKey(),
                'name' => $data['name'],
                'key_prefix' => $keyPrefix,
                'publishable_key' => $publishableKey,
                'secret_hash' => hash('sha256', $secret),
                'network' => $network,
                'lightning_network' => 'testnet4',
                'scopes' => array_values(array_unique($data['scopes'])),
                'expires_at' => Carbon::now()->addDays((int) $data['expires_in_days']),
            ]);

            $activity->log('developer.api_key.created', $user, 'Developer API credentials were created.', [
                'api_key_id' => $apiKey->getKey(),
                'key_prefix' => $keyPrefix,
                'publishable_key' => $publishableKey,
                'before' => null,
                'after' => [
                    'name' => $apiKey->name,
                    'network' => $network,
                    'lightning_network' => $apiKey->lightning_network,
                    'scopes' => $apiKey->scopes,
                    'expires_at' => $apiKey->expires_at?->toIso8601String(),
                ],
            ], $request);

            return $apiKey;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'API credentials created. Copy the secret now. It will not be shown again.',
            'data' => [
                'id' => $apiKey->getKey(),
                'name' => $apiKey->name,
                'publishable_key' => $publishableKey,
                'secret_key' => $plainSecret,
                'network' => $apiKey->network,
                'lightning_network' => $apiKey->lightning_network,
                'scopes' => $apiKey->scopes,
                'expires_at' => $apiKey->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function revokeKey(Request $request, int $apiKey, ActivityLogger $activity): JsonResponse
    {
        $key = DeveloperApiKey::query()->where('user_id', $request->user()->getKey())->whereKey($apiKey)->firstOrFail();
        if ($key->revoked_at === null) {
            DB::transaction(function () use ($key, $request, $activity): void {
                $before = ['revoked_at' => null, 'usable' => $key->isUsable()];
                $key->forceFill(['revoked_at' => now()])->save();
                $activity->log('developer.api_key.revoked', $request->user(), 'Developer API key revoked.', [
                    'api_key_id' => $key->getKey(), 'key_prefix' => $key->key_prefix, 'network' => $key->network,
                    'before' => $before,
                    'after' => ['revoked_at' => $key->revoked_at?->toIso8601String(), 'usable' => false],
                ], $request);
            }, 3);
        }

        return response()->json(['success' => true, 'message' => 'The API key has been revoked.', 'data' => $this->presentKey($key->fresh(), app(DeveloperEnvironmentConfigurationService::class))]);
    }

    public function rotateKey(Request $request, int $apiKey, ActivityLogger $activity, DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        $user = $request->user();
        $key = DeveloperApiKey::query()->where('user_id', $user->getKey())->whereKey($apiKey)->firstOrFail();
        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->first();

        if (! $account || ! $account->isActive()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'developer_access_inactive',
                    'message' => 'An active Developer Mode account is required to rotate API credentials.',
                ],
            ], 403);
        }

        // Live compliance is authoritative and must be checked before
        // environment availability, so an unapproved live key consistently
        // receives the policy response rather than an infrastructure conflict.
        if ($key->network === 'main' && ! $account->canUseLiveApi()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'live_access_not_approved',
                    'message' => 'Live API credentials cannot be rotated without current compliance approval.',
                ],
            ], 403);
        }

        if (! $key->isUsable()) {
            return response()->json(['success' => false, 'error' => ['code' => 'api_key_not_usable', 'message' => 'Only active API keys can be rotated.']], 409);
        }

        $environmentName = $key->network === 'main' ? 'live' : 'sandbox';
        if (! $environments->isAvailable($environmentName)) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_environment_unavailable', 'message' => 'The key environment is disabled or its assigned Bitcoin network is not ready.']], 409);
        }

        $environment = $key->network === 'main' ? 'live' : 'test';
        $identifier = bin2hex(random_bytes(8));
        $publishableKey = sprintf('afrik_%s_pk_%s', $environment, $identifier);
        $keyPrefix = sprintf('afrik_%s_sk_%s', $environment, $identifier);
        $secret = bin2hex(random_bytes(32));

        $replacement = DB::transaction(function () use ($key, $user, $keyPrefix, $publishableKey, $secret, $activity, $request): DeveloperApiKey {
            $replacement = DeveloperApiKey::query()->create([
                'user_id' => $key->user_id,
                'name' => $key->name,
                'key_prefix' => $keyPrefix,
                'publishable_key' => $publishableKey,
                'secret_hash' => hash('sha256', $secret),
                'network' => $key->network,
                'lightning_network' => $key->lightning_network,
                'scopes' => $key->scopes,
                'expires_at' => $key->expires_at,
            ]);

            $activity->log('developer.api_key.rotated', $user, 'A replacement Developer API key was created. The previous key remains active until revoked.', [
                'previous_api_key_id' => $key->getKey(),
                'replacement_api_key_id' => $replacement->getKey(),
                'before' => ['previous_key_usable' => $key->isUsable()],
                'after' => [
                    'replacement_key_usable' => $replacement->isUsable(),
                    'network' => $replacement->network,
                    'lightning_network' => $replacement->lightning_network,
                    'scopes' => $replacement->scopes,
                    'expires_at' => $replacement->expires_at?->toIso8601String(),
                    'previous_key_remains_active' => true,
                ],
            ], $request);

            return $replacement;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Replacement API key created. The previous key remains active until you revoke it.',
            'data' => [
                'id' => $replacement->getKey(),
                'name' => $replacement->name,
                'publishable_key' => $publishableKey,
                'secret_key' => $keyPrefix.'.'.$secret,
                'network' => $replacement->network,
                'scopes' => $replacement->scopes,
                'expires_at' => $replacement->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function deleteTestKey(Request $request, int $apiKey, ActivityLogger $activity): JsonResponse
    {
        $key = DeveloperApiKey::query()->where('user_id', $request->user()->getKey())->whereKey($apiKey)->firstOrFail();
        if ($key->network === 'main') {
            return response()->json(['success' => false, 'error' => ['code' => 'live_key_cannot_be_deleted', 'message' => 'Live API keys cannot be permanently deleted. Revoke the key instead.']], 409);
        }

        DB::transaction(function () use ($key, $request, $activity): void {
            $before = [
                'name' => $key->name,
                'network' => $key->network,
                'scopes' => $key->scopes,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'usable' => $key->isUsable() && $environmentAvailable,
            'environment_available' => $environmentAvailable,
            ];
            $activity->log('developer.api_key.deleted', $request->user(), 'A test Developer API key was permanently deleted.', [
                'api_key_id' => $key->getKey(), 'key_prefix' => $key->key_prefix, 'network' => $key->network,
                'before' => $before, 'after' => null,
            ], $request);
            $key->delete();
        }, 3);

        return response()->json(['success' => true, 'message' => 'The test API key was deleted.']);
    }

    private function presentAccount(DeveloperAccount $account): array
    {
        return [
            'id' => $account->getKey(),
            'status' => $account->status,
            'activated_at' => $account->activated_at?->toIso8601String(),
            'live_access_status' => $account->live_access_status,
            'live_requested_at' => $account->live_requested_at?->toIso8601String(),
            'live_reviewed_at' => $account->live_reviewed_at?->toIso8601String(),
            'live_rejection_reason' => $account->live_rejection_reason,
        ];
    }

    private function presentApplication($application): array
    {
        return [
            'id' => $application->getKey(),
            'reference' => $application->reference,
            'status' => $application->status,
            'applicant_type' => $application->applicant_type,
            'operating_country' => $application->operating_country,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'additional_information_request' => $application->additional_information_request,
            'additional_information_response' => $application->additional_information_response,
        ];
    }

    private function presentKey(DeveloperApiKey $key, DeveloperEnvironmentConfigurationService $environments): array
    {
        $environmentName = $key->network === 'main' ? 'live' : 'sandbox';
        $environmentAvailable = $environments->isAvailable($environmentName);
        return [
            'id' => $key->getKey(),
            'name' => $key->name,
            'key_prefix' => $key->key_prefix,
            'publishable_key' => $key->publishable_key,
            'network' => $key->network,
            'lightning_network' => $key->lightning_network,
            'scopes' => $key->scopes,
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'usable' => $key->isUsable() && $environmentAvailable,
            'environment_available' => $environmentAvailable,
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }
}
