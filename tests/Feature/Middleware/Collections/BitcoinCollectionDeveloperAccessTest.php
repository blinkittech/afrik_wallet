<?php

namespace Tests\Feature\Middleware\Collections;

use App\Middleware\Payments\Collections\BitcoinCollectionDeveloperAccessService;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperApp;
use App\Models\DeveloperEnvironmentConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

class BitcoinCollectionDeveloperAccessTest extends TestCase
{
    use RefreshDatabase;

    private function developerWithKey(array $keyOverrides = [], array $accountOverrides = []): array
    {
        $owner = User::factory()->create();
        $account = DeveloperAccount::query()->create(array_merge([
            'user_id' => $owner->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ], $accountOverrides));
        $app = DeveloperApp::query()->create([
            'developer_account_id' => $account->id,
            'name' => 'Collection test app',
            'status' => DeveloperApp::STATUS_ACTIVE,
        ]);
        $key = DeveloperApiKey::query()->create(array_merge([
            'user_id' => $owner->getKey(),
            'developer_app_id' => $app->id,
            'name' => 'Collection test key',
            'key_prefix' => 'afrik_test_' . bin2hex(random_bytes(6)),
            'secret_hash' => hash('sha256', random_bytes(32)),
            'network' => 'testnet4',
            'scopes' => ['payment_requests:read', 'payment_requests:write'],
            'expires_at' => now()->addDays(30),
        ], $keyOverrides));

        return [$owner, $account, $app, $key];
    }

    private function enableEnvironment(string $environment, bool $enabled = true): void
    {
        DeveloperEnvironmentConfiguration::query()->updateOrCreate(
            ['environment' => $environment],
            ['enabled' => $enabled, 'change_reason' => 'Collection access test'],
        );
    }

    public function test_authorizes_only_an_active_owner_key_with_write_scope_and_matching_sandbox_network(): void
    {
        [$owner, , , $key] = $this->developerWithKey();
        $this->enableEnvironment('sandbox');

        $authorized = app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'testnet4');

        $this->assertSame($key->id, $authorized->id);
    }

    public function test_rejects_a_key_without_collection_write_scope(): void
    {
        [$owner, , , $key] = $this->developerWithKey([
            'scopes' => ['payment_requests:read'],
        ]);
        $this->enableEnvironment('sandbox');

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'testnet4');
    }

    public function test_rejects_a_network_that_does_not_match_the_key_environment(): void
    {
        [$owner, , , $key] = $this->developerWithKey();
        $this->enableEnvironment('sandbox');
        $this->enableEnvironment('live');

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'main');
    }

    public function test_rejects_a_disabled_sandbox_environment(): void
    {
        [$owner, , , $key] = $this->developerWithKey();
        $this->enableEnvironment('sandbox', false);

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'testnet4');
    }

    public function test_rejects_a_key_owned_by_another_user(): void
    {
        [$owner, , , $key] = $this->developerWithKey();
        $otherOwner = User::factory()->create();
        $this->enableEnvironment('sandbox');

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($otherOwner, (int) $key->id, 'testnet4');
    }

    public function test_rejects_an_inactive_developer_application(): void
    {
        [$owner, , $app, $key] = $this->developerWithKey();
        $app->forceFill(['status' => DeveloperApp::STATUS_INACTIVE])->save();
        $this->enableEnvironment('sandbox');

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'testnet4');
    }

    public function test_live_key_requires_approved_compliance_access(): void
    {
        [$owner, , , $key] = $this->developerWithKey(['network' => 'main']);
        $this->enableEnvironment('live');

        $this->expectException(UnprocessableEntityHttpException::class);
        app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'main');
    }

    public function test_approved_live_key_can_use_only_the_live_mainnet_environment(): void
    {
        [$owner, , , $key] = $this->developerWithKey(
            ['network' => 'main'],
            ['live_access_status' => DeveloperAccount::LIVE_APPROVED],
        );
        $this->enableEnvironment('live');

        $authorized = app(BitcoinCollectionDeveloperAccessService::class)
            ->authorize($owner, (int) $key->id, 'main');

        $this->assertSame($key->id, $authorized->id);
    }

}
