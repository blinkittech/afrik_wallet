<?php

namespace Tests\Feature\Providers;

use App\Models\BtcMobileMoneyPayout;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutWebhookHandler;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class FiatPayoutWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_provider_signature_is_rejected_before_event_normalization(): void
    {
        $provider = $this->registerProvider([
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ], false);
        $provider->shouldNotReceive('normalizeWebhook');

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['signature' => 'invalid'])
            ->assertUnauthorized()
            ->assertJsonPath('ok', false);
    }

    public function test_unknown_transfer_reference_is_not_processed(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-NOT-FOUND',
            'reference' => 'CP-100',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertNotFound()
            ->assertJsonPath('ok', false);
    }

    public function test_callback_provider_identity_must_match_normalized_provider(): void
    {
        $this->registerProvider([
            'provider' => 'another-provider',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);
    }

    public function test_callback_currency_and_operator_must_be_supported_by_campay(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'SUCCESSFUL',
            'currency' => 'NGN',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);
    }

    public function test_callback_status_must_be_in_the_supported_lifecycle_vocabulary(): void
    {
        $this->registerProvider([
            'provider' => 'campay',
            'external_reference' => 'AFR-UNKNOWN',
            'status' => 'REVERSED',
            'currency' => 'XAF',
            'operator' => 'MTN',
        ]);

        $this->postJson('/api/webhooks/campay/btc-mobile-money', ['event' => 'callback'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);
    }

    private function registerProvider(array $event, bool $verified = true): Mockery\MockInterface
    {
        $provider = Mockery::mock(PayoutProvider::class . ', ' . PayoutWebhookHandler::class);
        $provider->shouldReceive('identifier')->andReturn('campay');
        $provider->shouldReceive('countries')->andReturn(['CM']);
        $provider->shouldReceive('currencies')->andReturn(['XAF']);
        $provider->shouldReceive('operators')->andReturn(['MTN', 'ORANGE']);
        $provider->shouldReceive('verifyWebhook')->andReturn($verified);
        if ($verified) {
            $provider->shouldReceive('normalizeWebhook')->andReturn($event);
        }

        app(PayoutProviderRegistry::class)->register($provider);

        return $provider;
    }
}
