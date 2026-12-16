<?php

namespace Tests\Feature\Admin;

use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPayoutProviderConfigurationApiTest extends TestCase
{
    use RefreshDatabase;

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

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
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
