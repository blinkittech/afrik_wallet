<?php

namespace Tests\Feature\Providers;

use App\Models\PayoutProviderEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class VerifyGraphSandboxCommandTest extends TestCase
{
    use RefreshDatabase;

    private function configureSandbox(): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph',
            'environment' => 'sandbox',
            'enabled' => true,
            'active' => false,
            'base_url' => 'https://graph-sandbox.test',
            'settings' => [
                'api_key' => 'sandbox-api-key',
                'signing_secret' => 'sandbox-signing-secret',
                'signing_mode' => 'required',
                'source_account_id' => 'sandbox-source-account',
                'source_type' => 'wallet_account',
            ],
        ]);
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'graph',
            'environment' => 'production',
            'enabled' => true,
            'active' => true,
            'base_url' => 'https://graph-production.test',
            'settings' => [
                'api_key' => 'production-api-key',
                'signing_secret' => 'production-signing-secret',
                'signing_mode' => 'required',
                'source_account_id' => 'production-source-account',
            ],
        ]);
    }

    public function test_bank_directory_check_is_pinned_to_sandbox_even_when_production_is_active(): void
    {
        $this->configureSandbox();
        Http::fake([
            'https://graph-sandbox.test/bank' => Http::response(['data' => [['code' => '000', 'name' => 'Sandbox Bank']]], 200),
            'https://graph-production.test/*' => Http::response(['error' => 'production must not be called'], 500),
        ]);

        $this->artisan('afrik:graph:sandbox-verify')
            ->expectsOutput('Graph sandbox authentication: OK')
            ->expectsOutput('Bank directory: 1 record(s) returned.')
            ->assertExitCode(0);

        Http::assertSent(fn ($request) => $request->url() === 'https://graph-sandbox.test/bank'
            && $request->hasHeader('Authorization', 'Bearer sandbox-api-key'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph-production.test'));
    }

    public function test_explicit_sandbox_payout_runs_resolution_destination_and_payout_without_production_calls(): void
    {
        $this->configureSandbox();
        Http::fake([
            'https://graph-sandbox.test/bank' => Http::response(['data' => [['code' => '000']]], 200),
            'https://graph-sandbox.test/bank/resolve/account' => Http::response(['data' => ['account_name' => 'Sandbox Beneficiary']], 200),
            'https://graph-sandbox.test/payout-destination' => Http::response(['data' => ['id' => 'sandbox-destination-1']], 200),
            'https://graph-sandbox.test/payout' => Http::response(['data' => ['transaction' => ['transaction_id' => 'sandbox-transaction-1', 'transaction_status' => 'successful']]], 200),
            'https://graph-production.test/*' => Http::response(['error' => 'production must not be called'], 500),
        ]);

        $this->artisan('afrik:graph:sandbox-verify', [
            '--account' => '0123456789',
            '--bank-code' => '000',
            '--submit-payout' => true,
            '--amount-kobo' => '10000',
            '--confirm-sandbox-payout' => 'SUBMIT-SANDBOX-PAYOUT',
        ])->expectsOutput('Graph transaction reference: sandbox-transaction-1')
            ->expectsOutput('Provider status: successful')
            ->assertExitCode(0);

        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph-sandbox.test/payout'
            && $request['amount'] === 10000
            && $request->hasHeader('Authorization', 'Bearer sandbox-api-key'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph-production.test'));
    }

    public function test_payout_submission_requires_explicit_confirmation_token(): void
    {
        $this->configureSandbox();
        Http::fake([
            'https://graph-sandbox.test/bank' => Http::response(['data' => [['code' => '000']]], 200),
            'https://graph-sandbox.test/bank/resolve/account' => Http::response(['data' => ['account_name' => 'Sandbox Beneficiary']], 200),
        ]);

        $this->artisan('afrik:graph:sandbox-verify', [
            '--account' => '0123456789',
            '--bank-code' => '000',
            '--submit-payout' => true,
            '--amount-kobo' => '10000',
        ])->assertExitCode(2);

        Http::assertSentCount(2);
    }

    public function test_existing_payout_lookup_is_pinned_to_sandbox_and_never_submits_a_payout(): void
    {
        $this->configureSandbox();
        Http::fake([
            'https://graph-sandbox.test/bank' => Http::response(['data' => [['code' => '000']]], 200),
            'https://graph-sandbox.test/payout/eea2b583fb9011f1a0f80affef376fc5' => Http::response([
                'data' => [
                    'transaction_id' => 'eea2b583fb9011f1a0f80affef376fc5',
                    'custom_reference' => 'AFRIK-SBX-EXISTING',
                    'status' => 'Payout Successful',
                    'currency' => 'NGN',
                    'amount' => 10000,
                    'charge' => 10000,
                ],
            ], 200),
            'https://graph-production.test/*' => Http::response(['error' => 'production must not be called'], 500),
        ]);

        $this->artisan('afrik:graph:sandbox-verify', [
            '--payout-id' => 'eea2b583fb9011f1a0f80affef376fc5',
        ])->expectsOutput('Existing Graph sandbox payout lookup: OK')
            ->expectsOutput('Provider status: Payout Successful')
            ->expectsOutput('Payout amount (minor units): 10000')
            ->expectsOutput('Currency: NGN')
            ->expectsOutput('Reported charge/fee (minor units): 10000')
            ->expectsOutput('Existing payout lookup complete. No payout was submitted.')
            ->assertExitCode(0);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph-sandbox.test/payout/eea2b583fb9011f1a0f80affef376fc5'
            && $request->hasHeader('Authorization', 'Bearer sandbox-api-key'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph-production.test'));
        Http::assertNotSent(fn ($request) => $request->url() === 'https://graph-sandbox.test/payout');
    }

}
