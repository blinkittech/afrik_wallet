<?php

namespace Tests\Feature\Providers;

use App\Models\PayoutProviderEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConfigureGraphSandboxCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_interactive_command_saves_encrypted_active_graph_sandbox_environment(): void
    {
        $this->artisan('afrik:graph:configure-sandbox')
            ->expectsQuestion('Graph sandbox API key', 'test-api-key')
            ->expectsQuestion('Graph sandbox signing secret', 'test-signing-secret')
            ->expectsQuestion('Graph sandbox source account ID', 'test-source-account')
            ->expectsConfirmation('Save these credentials as the active Graph sandbox environment?', 'yes')
            ->expectsOutput('Graph sandbox configuration saved and activated.')
            ->assertExitCode(0);

        $record = PayoutProviderEnvironment::query()
            ->where('provider_identifier', 'graph')
            ->where('environment', 'sandbox')
            ->firstOrFail();

        $this->assertTrue($record->enabled);
        $this->assertTrue($record->active);
        $this->assertSame('test-api-key', $record->settings['api_key']);
        $this->assertSame('test-signing-secret', $record->settings['signing_secret']);
        $this->assertSame('test-source-account', $record->settings['source_account_id']);
        $this->assertSame('optional', $record->settings['signing_mode']);
        $this->assertSame('wallet_account', $record->settings['source_type']);

        $this->assertStringNotContainsString('test-api-key', (string) $record->getRawOriginal('settings'));
        $this->assertStringNotContainsString('test-signing-secret', (string) $record->getRawOriginal('settings'));
    }

    public function test_declining_confirmation_does_not_create_environment(): void
    {
        $this->artisan('afrik:graph:configure-sandbox')
            ->expectsQuestion('Graph sandbox API key', 'test-api-key')
            ->expectsQuestion('Graph sandbox signing secret', 'test-signing-secret')
            ->expectsQuestion('Graph sandbox source account ID', 'test-source-account')
            ->expectsConfirmation('Save these credentials as the active Graph sandbox environment?', 'no')
            ->expectsOutput('No changes were made.')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('payout_provider_environments', [
            'provider_identifier' => 'graph',
            'environment' => 'sandbox',
        ]);
    }
}
