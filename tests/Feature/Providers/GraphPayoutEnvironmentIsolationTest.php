<?php

namespace Tests\Feature\Providers;

use App\Models\PayoutProviderEnvironment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Providers\Adapters\Graph\GraphApiClient;
use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;
use Illuminate\Support\Facades\Http;
use App\Services\Payouts\PayoutProviderEnvironmentResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class GraphPayoutEnvironmentIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_graph_sandbox_and_production_credentials_are_resolved_from_separate_records(): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox',
            'enabled' => true, 'active' => true, 'base_url' => 'https://api.useoval.com',
            'settings' => ['api_key' => 'sandbox-key', 'signing_secret' => 'sandbox-secret', 'source_account_id' => 'sandbox-source'],
            'change_reason' => 'Sandbox isolation test.',
        ]);
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'production',
            'enabled' => true, 'active' => false, 'base_url' => 'https://api.useoval.com',
            'settings' => ['api_key' => 'production-key', 'signing_secret' => 'production-secret', 'source_account_id' => 'production-source'],
            'change_reason' => 'Production isolation test.',
        ]);

        $resolver = app(PayoutProviderEnvironmentResolver::class);
        $sandbox = $resolver->resolve('graph', 'sandbox');
        $production = $resolver->resolve('graph', 'production');

        $this->assertSame('sandbox-key', $sandbox['settings']['api_key']);
        $this->assertSame('sandbox-source', $sandbox['settings']['source_account_id']);
        $this->assertSame('production-key', $production['settings']['api_key']);
        $this->assertSame('production-source', $production['settings']['source_account_id']);
        $this->assertSame('sandbox', $resolver->resolve('graph')['environment']);
    }


    public function test_default_environment_resolution_fails_closed_when_no_environment_is_active(): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox',
            'enabled' => true, 'active' => false, 'base_url' => 'https://graph-sandbox.test',
            'settings' => ['api_key' => 'sandbox-key'],
            'change_reason' => 'Inactive environment must not become an implicit default.',
        ]);

        $this->expectException(RuntimeException::class);
        app(PayoutProviderEnvironmentResolver::class)->resolve('graph');
    }

    public function test_explicitly_pinned_environment_remains_available_for_reconciliation_after_it_is_disabled(): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox',
            'enabled' => false, 'active' => false, 'base_url' => 'https://graph-sandbox.test',
            'settings' => ['api_key' => 'sandbox-key'],
            'change_reason' => 'Pinned payout reconciliation must retain its environment credentials.',
        ]);

        $resolved = app(PayoutProviderEnvironmentResolver::class)->resolve('graph', 'sandbox');
        $this->assertSame('sandbox-key', $resolved['settings']['api_key']);
        $this->assertSame('sandbox', $resolved['environment']);
    }

    public function test_graph_status_lookup_cannot_fall_back_to_sandbox_when_production_is_not_configured(): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox',
            'enabled' => true, 'active' => true, 'base_url' => 'https://api.useoval.com',
            'settings' => ['api_key' => 'sandbox-key'],
            'change_reason' => 'Sandbox-only isolation test.',
        ]);

        $this->expectException(RuntimeException::class);
        app(PayoutProviderEnvironmentResolver::class)->resolve('graph', 'production');
    }

    public function test_graph_status_uses_the_payouts_pinned_sandbox_environment_after_production_becomes_active(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-GRAPH-PINNED-STATUS', 'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main', 'country_code' => 'NG', 'currency_code' => 'NGN',
            'payout_rail' => 'nip_bank_transfer', 'recipient_reference' => '6171517954',
            'recipient_details' => ['account_number' => '6171517954', 'bank_code' => '120001', 'beneficiary_name' => 'Test Beneficiary'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 10000, 'recipient_amount_minor' => 10000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0, 'quote_snapshot' => ['test_fixture' => true],
            'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN, 'authorized_at' => now(), 'reserved_at' => now(),
            'ledger_posted_at' => now(), 'provider' => 'graph', 'provider_reference' => 'graph-tx-pinned',
            'provider_environment' => 'sandbox', 'provider_response' => ['destination_id' => 'destination-pinned'],
            'provider_submission_claimed_at' => now(),
        ]);
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox', 'enabled' => true, 'active' => false,
            'base_url' => 'https://graph-sandbox.test', 'settings' => ['api_key' => 'sandbox-key'],
            'change_reason' => 'Pinned status test.',
        ]);
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'production', 'enabled' => true, 'active' => true,
            'base_url' => 'https://graph-production.test', 'settings' => ['api_key' => 'production-key'],
            'change_reason' => 'Active environment switch test.',
        ]);
        Http::fake([
            'https://graph-sandbox.test/payout/graph-tx-pinned' => Http::response(['data' => [
                'transaction_id' => 'graph-tx-pinned', 'custom_reference' => 'AFRIK-GRAPH-PINNED-STATUS',
                'status' => 'successful', 'currency' => 'NGN', 'amount' => 10000,
                'destination_id' => 'destination-pinned', 'destination' => ['account_number' => '6171517954'],
            ]], 200),
            'https://graph-production.test/*' => Http::response(['error' => 'wrong environment'], 500),
        ]);

        $result = app(GraphNipPayoutAdapter::class)->status('graph-tx-pinned');

        $this->assertSame('sandbox', $result['environment']);
        $this->assertSame('SUCCESSFUL', $result['status']);
        $this->assertSame('AFRIK-GRAPH-PINNED-STATUS', $result['external_reference']);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph-sandbox.test/payout/graph-tx-pinned'
            && $request->hasHeader('Authorization', 'Bearer sandbox-key'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph-production.test'));
    }

    public function test_graph_submit_pins_environment_before_destination_network_request(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-GRAPH-PIN-BEFORE-HTTP', 'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main', 'country_code' => 'NG', 'currency_code' => 'NGN',
            'payout_rail' => 'nip_bank_transfer', 'recipient_reference' => '6171517954',
            'recipient_details' => ['account_number' => '6171517954', 'bank_code' => '120001', 'beneficiary_name' => 'Test Beneficiary'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal', 'funding_status' => 'not_required',
            'amount_sats' => 100000, 'gross_amount_minor' => 10000, 'recipient_amount_minor' => 10000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0, 'quote_snapshot' => ['test_fixture' => true],
            'status' => PayoutTransaction::STATUS_PROCESSING, 'authorized_at' => now(), 'reserved_at' => now(),
            'ledger_posted_at' => now(), 'provider' => 'graph', 'provider_submission_claimed_at' => now(),
        ]);
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph', 'environment' => 'sandbox', 'enabled' => true, 'active' => true,
            'base_url' => 'https://graph-sandbox.test', 'settings' => ['api_key' => 'sandbox-key', 'source_account_id' => 'sandbox-source'],
            'change_reason' => 'Pin-before-request test.',
        ]);
        Http::fake(function ($request) use ($payout) {
            if ($request->url() === 'https://graph-sandbox.test/payout-destination') {
                if ($payout->fresh()->provider_environment !== 'sandbox') {
                    return Http::response(['error' => 'environment was not pinned before request'], 500);
                }
                return Http::response(['data' => ['id' => 'destination-before-http']], 200);
            }
            if ($request->url() === 'https://graph-sandbox.test/payout') {
                return Http::response(['data' => [
                    'transaction_id' => 'graph-tx-before-http', 'custom_reference' => 'AFRIK-GRAPH-PIN-BEFORE-HTTP',
                    'status' => 'pending', 'currency' => 'NGN', 'amount' => 10000,
                ]], 200);
            }
            return Http::response(['error' => 'unexpected environment or endpoint'], 500);
        });

        $result = app(GraphNipPayoutAdapter::class)->submit([
            'amount' => 10000, 'currency' => 'NGN', 'external_reference' => $payout->reference,
            'recipient_details' => ['account_number' => '6171517954', 'bank_code' => '120001', 'beneficiary_name' => 'Test Beneficiary'],
        ]);

        $this->assertSame('sandbox', $payout->fresh()->provider_environment);
        $this->assertSame('sandbox', $result['environment']);
        $this->assertSame('graph-tx-before-http', $result['reference']);
        Http::assertSentCount(2);
    }

}
