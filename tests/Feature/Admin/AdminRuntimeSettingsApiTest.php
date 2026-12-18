<?php

namespace Tests\Feature\Admin;

use App\Models\RuntimeSetting;
use App\Models\User;
use App\Services\Settings\RuntimeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRuntimeSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_read_runtime_settings_and_separate_deployment_controls(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.deployment_controls.editable_via_api', false)
            ->assertJsonPath('data.deployment_controls.active_payout_corridor.country_code', 'CM')
            ->assertJsonPath('data.settings.bitcoin.deposit_confirmations.type', 'integer')
            ->assertJsonPath('data.settings.services.usd_xaf.rate_milli.group', 'fiat_exchange_rates')
            ->assertJsonPath('data.settings.customer_kyc.risk.manual_review_thresholds.CM.XAF.group', 'compliance_risk');
    }

    public function test_admin_can_update_allowlisted_runtime_settings_with_audit_reason(): void
    {
        $admin = $this->admin();
        $oldConfirmations = (int) config('bitcoin.deposit_confirmations');

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/settings', [
                'settings' => [
                    'bitcoin.deposit_confirmations' => 3,
                    'services.btc_mobile_money.platform_fee_bps' => 125,
                    'services.usd_xaf.rate_milli' => 625000,
                    'customer_kyc.risk.manual_review_thresholds.CM.XAF' => 500000,
                ],
                'reason' => 'Adjust confirmation and platform fee policy after operational review.',
            ])
            ->assertOk()
            ->assertJsonPath('data.settings.bitcoin.deposit_confirmations.value', 3)
            ->assertJsonPath('data.settings.services.btc_mobile_money.platform_fee_bps.value', 125)
            ->assertJsonPath('data.settings.services.usd_xaf.rate_milli.value', 625000)
            ->assertJsonPath('data.settings.customer_kyc.risk.manual_review_thresholds.CM.XAF.value', 500000);

        $this->assertDatabaseHas('runtime_settings', ['key' => 'bitcoin.deposit_confirmations']);
        $this->assertSame(3, config('bitcoin.deposit_confirmations'));
        $this->assertSame(125, config('services.btc_mobile_money.platform_fee_bps'));
        $this->assertSame(625000, config('services.usd_xaf.rate_milli'));
        $this->assertSame(500000, config('customer_kyc.risk.manual_review_thresholds.CM.XAF'));
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->getKey(),
            'event' => 'system.runtime_settings_updated',
        ]);
        $audit = \App\Models\ActivityLog::query()->where('event', 'system.runtime_settings_updated')->latest('id')->firstOrFail();
        $this->assertSame($oldConfirmations, $audit->metadata['before']['bitcoin.deposit_confirmations']);
        $this->assertSame(3, $audit->metadata['after']['bitcoin.deposit_confirmations']);

        app(RuntimeSettings::class)->apply();
        $this->assertSame(3, config('bitcoin.deposit_confirmations'));
    }

    public function test_api_rejects_environment_gates_secrets_and_unknown_configuration_keys(): void
    {
        $admin = $this->admin();
        $before = config('bitcoin.payouts.execution_hold');

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/settings', [
                'settings' => [
                    'bitcoin.payouts.execution_hold' => false,
                    'bitcoin.password' => 'not-allowed',
                    'services.campay.token' => 'not-allowed',
                ],
                'reason' => 'Attempt to change protected deployment settings.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_runtime_settings');

        $this->assertDatabaseCount('runtime_settings', 0);
        $this->assertSame($before, config('bitcoin.payouts.execution_hold'));
    }

    public function test_api_rejects_out_of_range_values_and_non_integer_values(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->patchJson('/api/admin/settings', [
                'settings' => [
                    'bitcoin.deposit_confirmations' => 0,
                    'services.btc_mobile_money.platform_fee_bps' => 10001,
                ],
                'reason' => 'Invalid values should never reach the runtime configuration.',
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('runtime_settings', 0);
    }

    public function test_non_admin_cannot_read_or_change_runtime_settings(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => false,
        ]);
        $token = $this->issueToken($user);

        $this->withToken($token)->getJson('/api/admin/settings')->assertForbidden();
        $this->withToken($token)->patchJson('/api/admin/settings', [
            'settings' => ['bitcoin.deposit_confirmations' => 2],
            'reason' => 'Unauthorized configuration change attempt.',
        ])->assertForbidden();

        $this->assertDatabaseCount('runtime_settings', 0);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => true,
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
