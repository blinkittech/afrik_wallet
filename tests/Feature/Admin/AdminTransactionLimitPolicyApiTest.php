<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\TransactionLimitPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminTransactionLimitPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_update_a_transaction_limit_policy_with_atomic_audit(): void
    {
        $admin = $this->admin();
        $token = $this->issueToken($admin);

        $created = $this->withToken($token)->postJson('/api/admin/compliance/transaction-limits', [
            'transaction_type' => 'btc_layer1_send',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 1000,
            'daily_limit' => 5000,
            'monthly_limit' => 20000,
            'is_enabled' => true,
            'reason' => 'Create the initial Cameroon unverified BTC send policy.',
        ])->assertCreated();

        $id = $created->json('data.id');
        $this->withToken($token)->patchJson("/api/admin/compliance/transaction-limits/{$id}", [
            'single_limit' => 1500,
            'reason' => 'Increase the single transaction limit after review.',
        ])->assertOk()->assertJsonPath('data.single_limit', 1500);

        $audit = ActivityLog::query()
            ->where('event', 'compliance.transaction_limit_policy_updated')
            ->latest('id')->firstOrFail();
        $this->assertSame($admin->getKey(), $audit->user_id);
        $this->assertSame(1000, (int) $audit->metadata['before']['single_limit']);
        $this->assertSame(1500, (int) $audit->metadata['after']['single_limit']);
        $this->assertSame('Increase the single transaction limit after review.', $audit->metadata['reason']);
    }

    public function test_admin_cannot_update_a_policy_into_an_existing_duplicate_scope(): void
    {
        $admin = $this->admin();
        $token = $this->issueToken($admin);
        $first = $this->createPolicy('CM', 'btc_layer1_send');
        $second = $this->createPolicy('NG', 'lightning_send');

        $this->withToken($token)->patchJson("/api/admin/compliance/transaction-limits/{$second->id}", [
            'transaction_type' => 'btc_layer1_send',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'reason' => 'Attempt to duplicate an existing policy scope.',
        ])->assertStatus(409);

        $this->assertSame('lightning_send', $second->fresh()->transaction_type);
        $this->assertSame(2, TransactionLimitPolicy::query()->count());
    }

    public function test_admin_cannot_create_a_policy_with_a_rail_incompatible_denomination(): void
    {
        $admin = $this->admin();
        config(['middleware.market.currency_by_country' => ['CM' => 'XAF']]);

        $this->withToken($this->issueToken($admin))->postJson('/api/admin/compliance/transaction-limits', [
            'transaction_type' => 'btc_layer1_send',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'XAF',
            'single_limit' => 1000,
            'daily_limit' => 5000,
            'monthly_limit' => 20000,
            'reason' => 'Attempt to configure BTC limits in fiat units.',
        ])->assertStatus(422);

        $this->assertDatabaseCount('transaction_limit_policies', 0);
    }

    public function test_non_admin_cannot_manage_transaction_limit_policies(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'is_admin' => false,
        ]);

        $this->withToken($this->issueToken($user))->postJson('/api/admin/compliance/transaction-limits', [
            'transaction_type' => 'btc_layer1_send',
            'country_code' => 'CM',
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 1000,
            'daily_limit' => 5000,
            'monthly_limit' => 20000,
            'reason' => 'Unauthorized policy creation attempt.',
        ])->assertForbidden();

        $this->assertDatabaseCount('transaction_limit_policies', 0);
    }

    private function createPolicy(string $country, string $type): TransactionLimitPolicy
    {
        return TransactionLimitPolicy::query()->create([
            'transaction_type' => $type,
            'country_code' => $country,
            'kyc_status' => 'unverified',
            'denomination' => 'SAT',
            'single_limit' => 1000,
            'daily_limit' => 5000,
            'monthly_limit' => 20000,
            'is_enabled' => true,
        ]);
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
