<?php

namespace Tests\Feature\Middleware;

use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\PayoutProviderConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncPayoutProviderCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_newly_registered_adapter_is_catalogued_disabled_without_overwriting_existing_settings(): void
    {
        $registry = app(PayoutProviderRegistry::class);
        $registry->register(new class implements PayoutProvider {
            public function identifier(): string { return 'testbank'; }
            public function countries(): array { return ['NG']; }
            public function currencies(): array { return ['NGN']; }
            public function operators(): array { return ['BANK_TRANSFER']; }
            public function submit(array $transfer): array { return ['status' => 'PENDING']; }
            public function status(string $providerReference): array { return ['status' => 'PENDING']; }
        });

        $this->artisan('afrik:payout-providers:sync')
            ->expectsOutputToContain('Created disabled: 2')
            ->assertExitCode(0);

        $newProvider = PayoutProviderConfiguration::query()->where('identifier', 'testbank')->firstOrFail();
        $this->assertFalse($newProvider->enabled);
        $this->assertFalse($newProvider->is_default);
        $this->assertSame(['NG'], $newProvider->countries);
        $this->assertSame(['NGN'], $newProvider->currencies);
        $this->assertSame(['BANK_TRANSFER'], $newProvider->operators);

        $graph = PayoutProviderConfiguration::query()->where('identifier', 'graph')->firstOrFail();
        $this->assertFalse($graph->enabled);
        $this->assertFalse($graph->is_default);
        $this->assertSame(['NG'], $graph->countries);
        $this->assertSame(['NGN'], $graph->currencies);

        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
            'change_reason' => 'Approved by an operator.',
        ]);

        $this->artisan('afrik:payout-providers:sync')->assertExitCode(0);

        $campay = PayoutProviderConfiguration::query()->where('identifier', 'campay')->firstOrFail();
        $this->assertTrue($campay->enabled);
        $this->assertTrue($campay->is_default);
        $this->assertSame('Approved by an operator.', $campay->change_reason);
    }
}
