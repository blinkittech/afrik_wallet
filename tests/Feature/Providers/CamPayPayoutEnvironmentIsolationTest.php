<?php

namespace Tests\Feature\Providers;

use App\Models\PayoutProviderEnvironment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Providers\Adapters\CamPay\CamPayPayoutAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class CamPayPayoutEnvironmentIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function payout(string $reference, ?string $providerReference = null, ?string $environment = null): PayoutTransaction
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create(['user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active']);
        return PayoutTransaction::query()->create([
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $reference, 'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN', 'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'], 'amount_sats' => 100000,
            'gross_amount_minor' => 10000, 'recipient_amount_minor' => 10000,
            'provider_fee_minor' => 0, 'platform_fee_minor' => 0,
            'status' => PayoutTransaction::STATUS_PROCESSING, 'provider' => 'campay',
            'provider_reference' => $providerReference, 'provider_environment' => $environment,
            'provider_submission_claimed_at' => now(), 'authorized_at' => now(), 'reserved_at' => now(),
            'ledger_posted_at' => now(),
        ]);
    }

    private function environment(string $name, bool $active, string $token, string $webhookKey): void
    {
        PayoutProviderEnvironment::query()->create([
            'provider_identifier' => 'campay', 'environment' => $name, 'enabled' => true,
            'active' => $active, 'base_url' => 'https://campay-'.$name.'.test',
            'settings' => ['token' => $token, 'webhook_key' => $webhookKey],
            'change_reason' => 'CamPay environment isolation test.',
        ]);
    }

    public function test_submit_pins_environment_before_network_request(): void
    {
        $payout = $this->payout('AFRIK-CAMPAY-PIN-SUBMIT');
        $this->environment('sandbox', true, 'sandbox-token', 'sandbox-hook');
        $this->environment('production', false, 'production-token', 'production-hook');
        Http::fake(function ($request) use ($payout) {
            if ($request->url() === 'https://campay-sandbox.test/api/withdraw/') {
                if ($payout->fresh()->provider_environment !== 'sandbox') {
                    return Http::response(['message' => 'not pinned before request'], 500);
                }
                return Http::response(['reference' => 'campay-sandbox-ref', 'status' => 'PENDING']);
            }
            return Http::response(['message' => 'wrong environment'], 500);
        });

        $result = app(CamPayPayoutAdapter::class)->submit([
            'amount' => 10000, 'currency' => 'XAF', 'recipient' => '237670000000',
            'description' => 'AFRIK test', 'external_reference' => $payout->reference,
        ]);

        $this->assertSame('sandbox', $payout->fresh()->provider_environment);
        $this->assertSame('sandbox', $result['environment']);
        Http::assertSent(fn ($request) => $request->url() === 'https://campay-sandbox.test/api/withdraw/'
            && $request->hasHeader('Authorization', 'Token sandbox-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'campay-production.test'));
    }

    public function test_status_and_webhook_authentication_use_payout_pinned_environment_after_active_switch(): void
    {
        $payout = $this->payout('AFRIK-CAMPAY-PIN-STATUS', 'campay-pinned-ref', 'sandbox');
        $this->environment('sandbox', false, 'sandbox-token', 'sandbox-hook');
        $this->environment('production', true, 'production-token', 'production-hook');
        Http::fake([
            'https://campay-sandbox.test/api/transaction/campay-pinned-ref/' => Http::response([
                'reference' => 'campay-pinned-ref', 'external_reference' => $payout->reference,
                'status' => 'SUCCESSFUL', 'currency' => 'XAF', 'operator' => 'MTN',
            ]),
            'https://campay-production.test/*' => Http::response(['message' => 'wrong environment'], 500),
        ]);

        $result = app(CamPayPayoutAdapter::class)->status('campay-pinned-ref');
        $this->assertSame('sandbox', $result['environment']);
        $this->assertSame('SUCCESSFUL', $result['status']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'campay-sandbox.test')
            && $request->hasHeader('Authorization', 'Token sandbox-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'campay-production.test'));

        $signature = $this->jwt('sandbox-hook', ['exp' => time() + 300]);
        $this->assertTrue(app(CamPayPayoutAdapter::class)->verifyWebhook([
            'external_reference' => $payout->reference, 'signature' => $signature,
        ]));
        $wrongSignature = $this->jwt('production-hook', ['exp' => time() + 300]);
        $this->assertFalse(app(CamPayPayoutAdapter::class)->verifyWebhook([
            'external_reference' => $payout->reference, 'signature' => $wrongSignature,
        ]));
    }

    public function test_pinned_environment_cannot_be_changed_after_assignment(): void
    {
        $payout = $this->payout('AFRIK-CAMPAY-IMMUTABLE', null, 'sandbox');
        $this->expectException(\LogicException::class);
        $payout->forceFill(['provider_environment' => 'production'])->save();
    }

    private function jwt(string $secret, array $claims): string
    {
        $encode = static fn (array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
        $header = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $payload = $encode($claims);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '=');
        return $header.'.'.$payload.'.'.$signature;
    }
}
