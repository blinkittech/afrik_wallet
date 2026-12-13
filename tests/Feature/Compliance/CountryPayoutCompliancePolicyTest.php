<?php

namespace Tests\Feature\Compliance;

use App\Models\CountryPayoutCompliancePolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\TestCase;

class CountryPayoutCompliancePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_enable_optional_kyc_only_with_all_three_unverified_limits(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/compliance/countries/CM/payout-policy', [
                'kyc_required' => false,
                'unverified_single_limit_xaf' => 25000,
                'unverified_daily_limit_xaf' => 100000,
                'unverified_monthly_limit_xaf' => 500000,
                'reason' => 'Enable limited low-value payouts to support Bitcoin adoption.',
            ])
            ->assertOk()
            ->assertJsonPath('data.kyc_mode', 'optional')
            ->assertJsonPath('data.unverified_single_limit_xaf', 25000);

        $this->assertDatabaseHas('country_payout_compliance_policies', [
            'country_code' => 'CM',
            'kyc_required' => false,
            'unverified_single_limit_xaf' => 25000,
            'unverified_daily_limit_xaf' => 100000,
            'unverified_monthly_limit_xaf' => 500000,
            'updated_by' => $admin->getKey(),
        ]);
    }

    public function test_optional_kyc_is_rejected_when_any_unverified_limit_is_missing(): void
    {
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/compliance/countries/CM/payout-policy', [
                'kyc_required' => false,
                'unverified_single_limit_xaf' => 25000,
                'unverified_daily_limit_xaf' => 100000,
                'reason' => 'Enable limited payouts without mandatory KYC.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('country_payout_compliance_policies', ['country_code' => 'CM']);
    }

    public function test_deployment_can_make_kyc_mandatory_for_a_country(): void
    {
        Config::set('customer_kyc.payout_policy.mandatory_countries', ['CM']);
        $admin = $this->admin();

        $this->withToken($this->issueToken($admin))
            ->putJson('/api/admin/compliance/countries/CM/payout-policy', [
                'kyc_required' => false,
                'unverified_single_limit_xaf' => 25000,
                'unverified_daily_limit_xaf' => 100000,
                'unverified_monthly_limit_xaf' => 500000,
                'reason' => 'Attempt to disable mandatory identity verification.',
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('country_payout_compliance_policies', ['country_code' => 'CM']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => true,
        ]);
        $admin->profile()->create([
            'phone_e164' => '+237670000333',
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Admin Road',
        ]);
        return $admin;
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
