<?php

namespace Tests\Feature\Admin;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\AdminRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformReportingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_uses_persisted_platform_counts_and_ledger_balances(): void
    {
        $admin = $this->readyAdmin();
        $user = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $custody = LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:regtest', 'name' => 'Bitcoin Custody Asset',
            'account_type' => 'asset', 'asset' => 'BTC', 'network' => 'regtest', 'status' => 'active',
        ]);
        $liability = LedgerAccount::query()->create([
            'user_id' => $user->getKey(), 'code' => 'BTC:USER:'.$user->getKey().':regtest',
            'name' => 'User Bitcoin Liability', 'account_type' => 'liability',
            'asset' => 'BTC', 'network' => 'regtest', 'status' => 'active',
        ]);
        $journal = LedgerTransaction::query()->create([
            'reference' => 'test-platform-report-1', 'type' => 'test_deposit', 'asset' => 'BTC',
            'network' => 'regtest', 'description' => 'Test journal', 'posted_at' => now(),
        ]);
        LedgerEntry::query()->create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $custody->id, 'direction' => 'debit', 'amount_sats' => 125000]);
        LedgerEntry::query()->create(['ledger_transaction_id' => $journal->id, 'ledger_account_id' => $liability->id, 'direction' => 'credit', 'amount_sats' => 125000]);

        $response = $this->withToken($this->issueToken($admin))->getJson('/api/admin/dashboard')->assertOk();
        $this->assertSame(1, $response->json('data.counts.customers'));
        $this->assertSame(1, $response->json('data.counts.administrators'));
        $this->assertTrue(collect($response->json('data.ledger_balances'))->contains(fn ($row) => $row['account_type'] === 'asset' && $row['normal_balance'] === 125000));
        $this->assertTrue(collect($response->json('data.ledger_balances'))->contains(fn ($row) => $row['account_type'] === 'liability' && $row['normal_balance'] === 125000));
    }

    public function test_admin_can_filter_and_inspect_only_posted_global_ledger_journals(): void
    {
        $admin = $this->readyAdmin();
        $account = LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:regtest', 'name' => 'Custody', 'account_type' => 'asset',
            'asset' => 'BTC', 'network' => 'regtest', 'status' => 'active',
        ]);
        $posted = LedgerTransaction::query()->create(['reference' => 'posted-ref', 'type' => 'deposit', 'asset' => 'BTC', 'network' => 'regtest', 'posted_at' => now()]);
        LedgerEntry::query()->create(['ledger_transaction_id' => $posted->id, 'ledger_account_id' => $account->id, 'direction' => 'debit', 'amount_sats' => 10]);
        LedgerEntry::query()->create(['ledger_transaction_id' => $posted->id, 'ledger_account_id' => $account->id, 'direction' => 'credit', 'amount_sats' => 10]);

        $token = $this->issueToken($admin);
        $this->withToken($token)->getJson('/api/admin/ledger/transactions?reference=posted-ref')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.reference', 'posted-ref');
        $this->withToken($token)->getJson('/api/admin/ledger/transactions/'.$posted->id)->assertOk()
            ->assertJsonPath('data.reference', 'posted-ref')->assertJsonCount(2, 'data.entries');
    }

    public function test_read_only_support_role_cannot_read_global_ledger_without_permission(): void
    {
        $admin = $this->readyAdmin();
        $support = AdminRole::query()->where('slug', 'support')->firstOrFail();
        $admin->adminRoles()->attach($support->id);

        $this->withToken($this->issueToken($admin))->getJson('/api/admin/ledger/balances')
            ->assertForbidden()->assertJsonPath('error.code', 'admin_permission_required');
    }

    public function test_non_admin_cannot_read_platform_reporting(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'profile_completed_at' => now()]);
        $this->withToken($this->issueToken($user))->getJson('/api/admin/dashboard')->assertForbidden();
    }

    private function readyAdmin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(), 'is_admin' => true,
        ]);
    }

    private function issueToken(User $user): string
    {
        $token = Str::random(80);
        $user->forceFill(['api_token_hash' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        return $token;
    }
}
