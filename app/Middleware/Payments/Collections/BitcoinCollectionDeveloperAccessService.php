<?php

namespace App\Middleware\Payments\Collections;

use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Services\Developer\DeveloperEnvironmentConfigurationService;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class BitcoinCollectionDeveloperAccessService
{
    public function __construct(
        private readonly DeveloperEnvironmentConfigurationService $environments,
    ) {}

    public function authorize(
        User $owner,
        int $apiKeyId,
        string $requestedNetwork,
        ?int $requestedAppId = null,
    ): DeveloperApiKey {
        $key = DeveloperApiKey::query()
            ->with(['app.developerAccount'])
            ->find($apiKeyId);

        if (! $key || ! $key->isUsable() || ! $key->app || ! $key->app->isUsable()) {
            throw new UnprocessableEntityHttpException('The WooCommerce developer API key is unavailable.');
        }

        $app = $key->app;
        $account = $app->developerAccount;

        if (! $account || ! $account->isActive()
            || (string) $account->user_id !== (string) $owner->getKey()
            || (string) $key->user_id !== (string) $owner->getKey()
            || (int) $app->getKey() !== (int) $key->developer_app_id
            || ($requestedAppId !== null && (int) $requestedAppId !== (int) $app->getKey())) {
            throw new UnprocessableEntityHttpException('The developer API key does not belong to this collection owner and application.');
        }

        if (! $key->allowsScope('payment_requests:write')) {
            throw new UnprocessableEntityHttpException('The developer API key does not have payment_requests:write permission.');
        }

        if (! in_array($requestedNetwork, ['main', 'testnet4'], true)
            || $key->network !== $requestedNetwork) {
            throw new UnprocessableEntityHttpException('The requested collection network does not match the developer API key environment.');
        }

        $environment = $requestedNetwork === 'main' ? 'live' : 'sandbox';
        if (! $this->environments->isAvailable($environment)) {
            throw new UnprocessableEntityHttpException('The developer API key environment is disabled or its assigned Bitcoin network is unavailable.');
        }

        if ($requestedNetwork === 'main' && ! $account->canUseLiveApi()) {
            throw new UnprocessableEntityHttpException('Live collection access is not approved for this developer account.');
        }

        return $key;
    }
}
