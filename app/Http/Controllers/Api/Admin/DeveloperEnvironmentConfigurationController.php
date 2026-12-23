<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeveloperEnvironmentConfiguration;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperEnvironmentConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeveloperEnvironmentConfigurationController extends Controller
{
    public function index(DeveloperEnvironmentConfigurationService $environments): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'environments' => [
                $environments->status('sandbox'),
                $environments->status('live'),
            ],
            'security' => [
                'network_binding_is_immutable' => true,
                'sandbox_network' => 'testnet4',
                'live_network' => 'main',
                'infrastructure_credentials_source' => 'deployment_environment',
                'secrets_exposed' => false,
            ],
        ]]);
    }

    public function update(Request $request, string $environment, DeveloperEnvironmentConfigurationService $environments, ActivityLogger $activity): JsonResponse
    {
        $environment = strtolower(trim($environment));
        abort_unless(in_array($environment, ['sandbox', 'live'], true), 404);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $status = $environments->status($environment);
        if (! $status['configuration_store_ready']) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'developer_environment_configuration_unavailable',
                'message' => 'Apply the AFRIK developer environment configuration migration before changing environment availability.',
            ]], 503);
        }
        if ($data['enabled'] && ! $status['rpc_configured']) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'developer_network_not_ready',
                'message' => 'The assigned Bitcoin network profile is not enabled and fully configured in the AFRIK deployment environment.',
            ]], 422);
        }

        $record = DB::transaction(function () use ($environment, $data, $request, $activity): DeveloperEnvironmentConfiguration {
            $record = DeveloperEnvironmentConfiguration::query()->firstOrNew(['environment' => $environment]);
            $before = ['enabled' => (bool) ($record->enabled ?? true)];
            $record->enabled = (bool) $data['enabled'];
            $record->changed_by = $request->user()->getKey();
            $record->change_reason = trim($data['reason']);
            $record->save();
            $activity->log('developer.environment.configuration_updated', $request->user(), 'Developer API environment availability changed.', [
                'environment' => $environment,
                'network' => DeveloperEnvironmentConfigurationService::ENVIRONMENTS[$environment]['network'],
                'before' => $before,
                'after' => ['enabled' => (bool) $record->enabled],
                'reason' => trim($data['reason']),
            ], $request);
            return $record;
        }, 3);

        return response()->json(['success' => true, 'message' => 'Developer environment availability updated.', 'data' => $environments->status($environment)]);
    }

    public function test(string $environment, DeveloperEnvironmentConfigurationService $environments, \App\Services\Bitcoin\BitcoinRpcClient $bitcoin, ActivityLogger $activity, Request $request): JsonResponse
    {
        $environment = strtolower(trim($environment));
        abort_unless(in_array($environment, ['sandbox', 'live'], true), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $status = $environments->status($environment);
        if (! $status['rpc_configured']) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_network_not_ready', 'message' => 'The assigned Bitcoin network profile is not configured.']], 409);
        }

        try {
            $info = $bitcoin->withNetwork($status['network'], fn () => $bitcoin->getBlockchainInfo());
            $actual = strtolower((string) ($info['chain'] ?? ''));
            if ($actual !== $status['network']) throw new \RuntimeException('Bitcoin Core reported a different network than the developer environment requires.');
            $result = ['connected' => true, 'chain_verified' => true, 'network' => $actual, 'blocks' => (int) ($info['blocks'] ?? 0), 'headers' => (int) ($info['headers'] ?? 0), 'secrets_exposed' => false];
            $lightningStatus = $status['lightning_configured']
                ? ['configured' => true, 'connected' => false, 'network_verified' => false]
                : ['configured' => false, 'connected' => false, 'network_verified' => false];
            if ($status['lightning_configured']) {
                try {
                    $lnd = app(\App\Services\Lightning\LndRestClient::class);
                    $lightningInfo = $lnd->withNetwork($status['lightning_network'], fn () => $lnd->getInfo());
                    $lightningActual = strtolower((string) data_get($lightningInfo, 'chains.0.network', ''));
                    $lightningStatus = [
                        'configured' => true,
                        'connected' => true,
                        'network_verified' => $lightningActual === $status['lightning_network'],
                        'network' => $lightningActual !== '' ? $lightningActual : null,
                        'synced_to_chain' => (bool) data_get($lightningInfo, 'synced_to_chain', false),
                    ];
                    if (! $lightningStatus['network_verified']) {
                        $lightningStatus['connected'] = false;
                        $lightningStatus['error'] = 'The LND node reported a different network.';
                    }
                } catch (\Throwable) {
                    $lightningStatus = ['configured' => true, 'connected' => false, 'network_verified' => false, 'error' => 'The assigned Lightning node could not be verified.'];
                }
            }
            $result['lightning'] = $lightningStatus;
            $activity->log('developer.environment.diagnostic_passed', $request->user(), 'Developer environment Bitcoin network verification passed.', ['environment' => $environment, 'result' => $result, 'reason' => trim($data['reason'])], $request);
            return response()->json(['success' => true, 'data' => $result]);
        } catch (\Throwable) {
            $activity->log('developer.environment.diagnostic_failed', $request->user(), 'Developer environment Bitcoin network verification failed.', ['environment' => $environment, 'reason' => trim($data['reason'])], $request);
            return response()->json(['success' => false, 'error' => ['code' => 'developer_network_verification_failed', 'message' => 'The Bitcoin node could not be verified against the required developer network.']], 422);
        }
    }
}
