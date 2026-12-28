<?php

namespace Tests\Feature\Admin;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Providers\Adapters\CamPay\CamPayApiClient;
use App\Models\PayoutProviderConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminPayoutProviderConfigurationApiTest extends TestCase
{
    use RefreshDatabase;


    public function test_provider_catalogue_lists_unconfigured_code_registered_adapters_and_admin_can_add_one(): void
    {
        $admin = $this->admin();
        $token = $this->issueToken($admin);

        $this->withToken($token)->getJson('/api/admin/payment-providers')
            ->assertOk()
            ->assertJsonPath('data.0.identifier', 'campay')
            ->assertJsonPath('data.0.configured', true)
            ->assertJsonPath('data.1.identifier', 'graph')
            ->assertJsonPath('data.1.configured', false)
            ->assertJsonPath('data.1.registered', true)
            ->assertJsonPath('data.1.enabled', false);

        $this->withToken($token)->postJson('/api/admin/payment-providers', [
            'identifier' => 'graph',
            'countries' => ['NG'],
            'currencies' => ['NGN'],
            'operators' => [],
            'reason' => 'Add the reviewed Graph NIP adapter to the administrator managed payout catalogue.',
        ])->assertCreated()
            ->assertJsonPath('data.identifier', 'graph')
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.enabled', false);

        $this->assertDatabaseHas('payout_provider_configurations', [
            'identifier' => 'graph', 'enabled' => false, 'is_default' => false,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'payments.payout_provider_configuration_created',
        ]);
    }

    public function test_provider_activation_requires_a_successful_test_of_the_current_environment_configuration(): void
    {
        // This test verifies provider configuration and connection-test behaviour, not HTTP rate limiting.
        // Keep the production throttle intact while preventing shared cache state from making this test order-dependent.
        $this->withoutMiddleware(ThrottleRequests::class);

        $admin = $this->admin();
        $token = $this->issueToken($admin);
        $this->withToken($token)->postJson('/api/admin/payment-providers', [
            'identifier' => 'graph', 'countries' => ['NG'], 'currencies' => ['NGN'], 'operators' => [],
            'reason' => 'Register Graph before configuring its isolated sandbox environment and credentials.',
        ])->assertCreated();

        $this->withToken($token)->putJson('/api/admin/payment-providers/graph/environment', [
            'environment' => 'sandbox', 'enabled' => true, 'active' => true,
            'base_url' => 'https://graph-sandbox.example',
            'settings' => [
                'api_key' => 'graph-sandbox-key', 'source_account_id' => 'sandbox-source',
                'source_type' => 'wallet_account', 'signing_mode' => 'optional',
            ],
            'reason' => 'Configure the Graph sandbox endpoint and required source account credentials.',
        ])->assertOk();

        $this->withToken($token)->patchJson('/api/admin/payment-providers/graph', [
            'enabled' => true,
            'reason' => 'Attempt to enable Graph before verifying its current sandbox credentials.',
        ])->assertUnprocessable();

        Http::fake(['graph-sandbox.example/bank' => Http::response(['data' => []], 200)]);
        $this->withToken($token)->postJson('/api/admin/payment-providers/graph/environment/test', [
            'environment' => 'sandbox',
            'reason' => 'Verify the configured Graph sandbox API key and source account connection.',
        ])->assertOk()->assertJsonPath('data.verified', true);

        $this->assertDatabaseHas('payout_provider_environments', [
            'provider_identifier' => 'graph', 'environment' => 'sandbox', 'last_test_passed' => true,
        ]);

        $this->withToken($token)->patchJson('/api/admin/payment-providers/graph', [
            'enabled' => true,
            'reason' => 'Enable Graph after its current sandbox environment passed connection verification.',
        ])->assertOk()->assertJsonPath('data.enabled', true);

        $this->withToken($token)->putJson('/api/admin/payment-providers/graph/environment', [
            'environment' => 'sandbox', 'enabled' => true, 'active' => true,
            'base_url' => 'https://graph-sandbox.example',
            'settings' => [
                'api_key' => 'rotated-graph-sandbox-key', 'source_account_id' => 'sandbox-source',
                'source_type' => 'wallet_account', 'signing_mode' => 'optional',
            ],
            'reason' => 'Rotate the Graph sandbox API key and invalidate the previous environment test.',
        ])->assertOk()->assertJsonPath('data.provider_disabled', true);

        $this->assertDatabaseHas('payout_provider_configurations', [
            'identifier' => 'graph', 'enabled' => false, 'is_default' => false,
        ]);
        $this->assertDatabaseHas('payout_provider_environments', [
            'provider_identifier' => 'graph', 'environment' => 'sandbox', 'last_test_passed' => false,
        ]);
    }

    public function test_admin_can_disable_registered_provider_with_audited_reason(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/payment-providers/campay', [
                'enabled' => false,
                'reason' => 'Temporarily disable new CamPay payout dispatch during provider maintenance.',
            ])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.effective', false);

        $this->assertFalse(app(PayoutProviderRegistry::class)->isEnabled('campay'));
        $this->assertDatabaseHas('payout_provider_configurations', [
            'identifier' => 'campay', 'enabled' => false, 'changed_by' => $admin->getKey(),
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'payments.payout_provider_configuration_updated',
        ]);
    }

    public function test_admin_can_narrow_provider_routing_to_code_supported_corridors_and_audit_before_after(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/payment-providers/campay', [
                'operators' => ['MTN'],
                'reason' => 'Temporarily route only MTN payouts while Orange is under maintenance.',
            ])
            ->assertOk()
            ->assertJsonPath('data.operators.0', 'MTN')
            ->assertJsonPath('data.supported_operators.1', 'ORANGE');

        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $this->assertSame(['MTN'], $configuration->operators);
        $audit = \App\Models\ActivityLog::query()->where('event', 'payments.payout_provider_configuration_updated')->latest('id')->firstOrFail();
        $this->assertSame(['MTN', 'ORANGE'], $audit->metadata['before']['campay']['operators']);
        $this->assertSame(['MTN'], $audit->metadata['after']['campay']['operators']);
        $this->assertSame($admin->getKey(), $configuration->changed_by);
    }

    public function test_admin_cannot_configure_provider_routing_beyond_registered_adapter_capabilities(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/payment-providers/campay', [
                'countries' => ['NG'],
                'reason' => 'Attempt to route payouts through an unsupported country.',
            ])
            ->assertUnprocessable();

        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $this->assertSame(['CM'], $configuration->countries);
    }

    public function test_admin_cannot_activate_an_adapter_that_is_not_registered_in_code(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/payment-providers/unknown-provider', [
                'enabled' => true,
                'reason' => 'Attempt to enable an adapter without a reviewed implementation.',
            ])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'provider_adapter_not_registered');

        $this->assertDatabaseMissing('payout_provider_configurations', ['identifier' => 'unknown-provider']);
    }

    public function test_provider_catalogue_read_reports_effective_enablement_independently_of_default_flag(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true, 'is_default' => false,
        ]);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/payment-providers')
            ->assertOk()
            ->assertJsonPath('data.0.identifier', 'campay')
            ->assertJsonPath('data.0.effective', true);
    }

    public function test_admin_can_disable_a_country_market_without_deleting_it(): void
    {
        $market = \App\Models\PayoutMarket::query()->create([
            'country_code' => 'NG',
            'country_name' => 'Nigeria',
            'enabled' => true,
            'default_adapter' => 'graph',
        ]);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payout-markets/NG/disable', [
                'reason' => 'Temporarily suspend this market during corridor configuration review.',
            ])
            ->assertOk()
            ->assertJsonPath('data.country_code', 'NG')
            ->assertJsonPath('data.enabled', false);

        $this->assertDatabaseHas('payout_markets', [
            'id' => $market->id,
            'country_code' => 'NG',
            'enabled' => false,
            'changed_by' => $admin->getKey(),
        ]);
    }

    public function test_provider_diagnostics_endpoint_returns_safe_adapter_status(): void
    {
        config(['services.campay.enabled' => true]);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/payment-providers/campay/diagnostics')
            ->assertOk()
            ->assertJsonPath('data.identifier', 'campay')
            ->assertJsonPath('data.registered', true)
            ->assertJsonMissingPath('data.diagnostics.token')
            ->assertJsonMissingPath('data.diagnostics.webhook_key');
    }


    public function test_admin_can_configure_and_verify_environment_scoped_provider_credentials(): void
    {
        config(['services.fiat_payouts.enabled' => true]);
        $admin = $this->admin();
        Http::fake([
            'campay-sandbox.example/balance/' => Http::response(['balance' => 100000], 200),
        ]);

        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/payment-providers/campay/environment', [
                'environment' => 'sandbox',
                'enabled' => true,
                'active' => true,
                'base_url' => 'https://campay-sandbox.example',
                'settings' => ['token' => 'sandbox-private-token', 'webhook_key' => 'sandbox-webhook-secret'],
                'reason' => 'Configure isolated sandbox credentials for provider verification.',
            ])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.configured_settings.token', true)
            ->assertJsonMissing(['sandbox-private-token']);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'payments.payout_provider_environment_updated',
        ]);

        $environment = \App\Models\PayoutProviderEnvironment::query()
            ->where('provider_identifier', 'campay')->where('environment', 'sandbox')->firstOrFail();
        $this->assertSame('sandbox-private-token', $environment->settings['token']);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payment-providers/campay/environment/test', [
                'environment' => 'sandbox',
                'reason' => 'Verify the saved sandbox credentials and API endpoint.',
            ])
            ->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.result.authentication', 'passed');

        Http::assertSent(fn ($request) => $request->url() === 'https://campay-sandbox.example/balance/'
            && $request->hasHeader('Authorization', 'Token sandbox-private-token'));
        $this->assertDatabaseHas('payout_provider_environments', [
            'provider_identifier' => 'campay', 'environment' => 'sandbox', 'last_test_passed' => true,
        ]);
    }

    public function test_campay_production_environment_prefers_admin_saved_credentials_and_binds_verification_to_them(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'services.fiat_payouts.enabled' => true,
            'services.campay.enabled' => true,
            // Deliberately conflicting deployment fallback values. Saved admin
            // environment values must win when present.
            'services.campay.base_url' => 'https://stale-env-endpoint.example',
            'services.campay.token' => 'stale-env-token',
            'services.campay.username' => '',
            'services.campay.password' => '',
            'services.campay.webhook_key' => 'stale-env-webhook',
        ]);

        $admin = $this->admin();
        $environment = \App\Models\PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'campay',
            'environment' => 'production',
            'enabled' => true,
            'active' => true,
            'base_url' => 'https://campay-live-from-admin.example/',
            'settings' => [
                'token' => 'admin-production-token',
                'webhook_key' => 'admin-production-webhook',
            ],
            'change_reason' => 'Configure production credentials through the encrypted admin environment form.',
        ]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        Http::fake([
            'https://campay-live-from-admin.example/balance/' => Http::response(['balance' => 12345], 200),
        ]);

        $this->withToken($this->issueToken($admin))
            ->postJson('/api/admin/payment-providers/campay/environment/test', [
                'environment' => 'production',
                'reason' => 'Verify CamPay production using the encrypted administrator-saved endpoint and credentials.',
            ])
            ->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.result.environment', 'production');

        Http::assertSent(fn ($request) => $request->url() === 'https://campay-live-from-admin.example/balance/'
            && $request->hasHeader('Authorization', 'Token admin-production-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'stale-env-endpoint.example'));
        $this->assertTrue(app(PayoutProviderRegistry::class)->isEnabled('campay'));

        // Changing the deployment fallback does not invalidate a test when the
        // effective admin-managed production values remain unchanged.
        config(['services.campay.token' => 'rotated-stale-env-token']);
        $this->assertTrue(app(PayoutProviderRegistry::class)->isEnabled('campay'));

        // Changing the saved production secret invalidates the prior test.
        $environment->forceFill(['settings' => [
            'token' => 'rotated-admin-production-token',
            'webhook_key' => 'admin-production-webhook',
        ]])->save();
        $this->assertFalse(app(PayoutProviderRegistry::class)->isEnabled('campay'));
    }

    public function test_campay_production_activation_uses_the_same_admin_saved_fingerprint_as_connection_test(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'services.fiat_payouts.enabled' => true,
            'services.campay.base_url' => 'https://stale-env-endpoint.example',
            'services.campay.token' => 'stale-env-token',
            'services.campay.username' => '',
            'services.campay.password' => '',
            'services.campay.webhook_key' => 'stale-env-webhook',
        ]);
        $admin = $this->admin();
        $token = $this->issueToken($admin);

        $this->withToken($token)->putJson('/api/admin/payment-providers/campay/environment', [
            'environment' => 'production',
            'enabled' => true,
            'active' => true,
            'base_url' => 'https://campay-live.example',
            'settings' => [
                'token' => 'admin-live-token',
                'webhook_key' => 'admin-live-webhook-secret',
            ],
            'reason' => 'Configure the live CamPay production environment using encrypted administrator settings.',
        ])->assertOk();

        Http::fake([
            'campay-live.example/balance/' => Http::response(['balance' => 100000], 200),
        ]);

        $this->withToken($token)->postJson('/api/admin/payment-providers/campay/environment/test', [
            'environment' => 'production',
            'reason' => 'Verify live CamPay production endpoint and saved credentials before activation.',
        ])->assertOk()->assertJsonPath('data.verified', true);

        Http::assertSent(fn ($request) => $request->url() === 'https://campay-live.example/balance/'
            && $request->hasHeader('Authorization', 'Token admin-live-token'));

        $this->withToken($token)->patchJson('/api/admin/payment-providers/campay', [
            'enabled' => true,
            'make_default' => true,
            'countries' => ['CM'],
            'currencies' => ['XAF'],
            'operators' => ['MTN', 'ORANGE'],
            'reason' => 'Enable CamPay for the verified Cameroon XAF production Local payouts corridor.',
        ])->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.is_default', true);
    }

    public function test_environment_configuration_rejects_settings_not_declared_by_adapter(): void
    {
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/payment-providers/campay/environment', [
                'environment' => 'sandbox',
                'enabled' => true,
                'active' => false,
                'base_url' => 'https://campay-sandbox.example',
                'settings' => ['made_up_secret' => 'not-accepted'],
                'reason' => 'Attempt to submit an undeclared provider configuration field.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('payout_provider_environments', [
            'provider_identifier' => 'campay', 'environment' => 'sandbox',
        ]);
    }

    public function test_adapter_activation_does_not_require_a_provider_specific_env_enable_switch(): void
    {
        config([
            'services.fiat_payouts.enabled' => true,
            'services.campay.enabled' => false,
            'services.fiat_payouts.disabled_providers' => [],
        ]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update(['enabled' => true]);

        $this->assertTrue(app(PayoutProviderRegistry::class)->isEnabled('campay'));
    }


    public function test_cam_pay_environment_activation_requires_a_complete_authentication_option(): void
    {
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/payment-providers/campay/environment', [
                'environment' => 'sandbox',
                'enabled' => true,
                'active' => true,
                'base_url' => 'https://campay-sandbox.example',
                'settings' => ['username' => 'merchant-user'],
                'reason' => 'Attempt to activate an incomplete sandbox authentication configuration.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('payout_provider_environments', [
            'provider_identifier' => 'campay', 'environment' => 'sandbox',
        ]);
    }

    public function test_graph_production_environment_requires_request_signing_secret_and_required_mode(): void
    {
        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/payment-providers/graph/environment', [
                'environment' => 'production',
                'enabled' => true,
                'active' => true,
                'base_url' => 'https://graph-production.example',
                'settings' => [
                    'api_key' => 'graph-production-key',
                    'source_account_id' => 'source-123',
                    'source_type' => 'wallet_account',
                    'signing_mode' => 'optional',
                ],
                'reason' => 'Attempt to activate Graph production without mandatory request signing.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('payout_provider_environments', [
            'provider_identifier' => 'graph', 'environment' => 'production',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
    }

    public function test_admin_can_store_encrypted_campay_credentials_without_exposing_secret_values(): void
    {
        config([
            'services.campay.token' => null,
            'services.campay.username' => null,
            'services.campay.password' => null,
            'services.campay.webhook_key' => null,
        ]);
        $admin = $this->admin();
        $secrets = [
            'token' => 'campay-private-api-token',
            'webhook_key' => 'campay-private-webhook-secret',
        ];

        $response = $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/payment-providers/campay', [
                'credentials' => $secrets,
                'reason' => 'Configure CamPay API and webhook credentials for the approved payout corridor.',
            ])
            ->assertOk()
            ->assertJsonPath('data.configured_credentials.token', true)
            ->assertJsonPath('data.configured_credentials.webhook_key', true);

        $response->assertDontSee('campay-private-api-token');
        $response->assertDontSee('campay-private-webhook-secret');

        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $this->assertSame($secrets, $configuration->settings['credentials']);

        $rawSettings = \Illuminate\Support\Facades\DB::table('payout_provider_configurations')
            ->where('identifier', 'campay')->value('settings');
        $this->assertIsString($rawSettings);
        $this->assertStringNotContainsString('campay-private-api-token', $rawSettings);
        $this->assertStringNotContainsString('campay-private-webhook-secret', $rawSettings);

        $audit = \App\Models\ActivityLog::query()
            ->where('event', 'payments.payout_provider_configuration_updated')->latest('id')->firstOrFail();
        $this->assertSame(['token', 'webhook_key'], $audit->metadata['credential_fields_updated']);
        $this->assertStringNotContainsString('campay-private-api-token', json_encode($audit->metadata));
    }

    public function test_campay_adapter_uses_encrypted_database_credentials_and_reports_configuration(): void
    {
        config([
            'services.campay.token' => null,
            'services.campay.username' => null,
            'services.campay.password' => null,
            'services.campay.webhook_key' => null,
        ]);

        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $configuration->settings = [
            'credentials' => [
                'token' => 'database-campay-token',
                'webhook_key' => 'database-webhook-secret',
            ],
        ];
        $configuration->save();

        $diagnostics = app(CamPayApiClient::class)->diagnostics();

        $this->assertTrue($diagnostics['credentials_configured']);
        $this->assertTrue($diagnostics['webhook_verification_configured']);
        $this->assertArrayNotHasKey('token', $diagnostics);
        $this->assertArrayNotHasKey('webhook_key', $diagnostics);
    }

    public function test_provider_catalogue_exposes_supported_countries_currencies_and_safe_credential_status(): void
    {
        config([
            'services.campay.token' => null,
            'services.campay.username' => null,
            'services.campay.password' => null,
            'services.campay.webhook_key' => null,
        ]);
        $configuration = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $configuration->settings = ['credentials' => ['token' => 'private-token']];
        $configuration->save();

        $admin = $this->admin();
        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/payment-providers')
            ->assertOk()
            ->assertJsonPath('data.0.supported_countries.0', 'CM')
            ->assertJsonPath('data.0.supported_currencies.0', 'XAF')
            ->assertJsonPath('data.0.credential_fields.token', 'API token')
            ->assertJsonPath('data.0.environment_schema.settings.token.label', 'API token')
            ->assertJsonPath('data.0.configured_credentials.token', true)
            ->assertJsonMissing(['token' => 'private-token']);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill([
            'api_token_hash' => hash('sha256', $token),
            'api_token_expires_at' => now()->addDay(),
        ])->save();
        return $token;
    }
}
