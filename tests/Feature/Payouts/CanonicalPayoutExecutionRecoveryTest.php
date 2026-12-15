<?php

namespace Tests\Feature\Payouts;

use App\Models\PayoutTransaction;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\PayoutProviderConfiguration;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Contracts\Providers\PayoutRailCapabilities;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Models\User;
use App\Models\Wallet;
use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalPayoutExecutionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeout_recovery_marks_canonical_payout_unknown_without_a_legacy_projection(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => 'main',
            'status' => 'active',
        ]);

        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'reference' => 'AFRIK-CANONICAL-TIMEOUT-' . strtoupper(fake()->unique()->lexify('??????')),
            'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main',
            'country_code' => 'CM',
            'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money',
            'operator' => 'MTN',
            'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain',
            'funding_source' => 'internal',
            'funding_status' => 'not_required',
            'amount_sats' => 100_000,
            'gross_amount_minor' => 60_000,
            'recipient_amount_minor' => 59_400,
            'provider_fee_minor' => 600,
            'platform_fee_minor' => 0,
            'quote_snapshot' => ['test_fixture' => true],
            'status' => PayoutTransaction::STATUS_PROCESSING,
            'authorized_at' => now()->subMinutes(10),
            'reserved_at' => now()->subMinutes(10),
            'ledger_posted_at' => now()->subMinutes(10),
            'provider' => 'campay',
            'provider_submission_claimed_at' => now()->subMinutes(10),
            'provider_status' => 'SUBMITTING',
        ]);

        $this->assertNull($payout->legacy_btc_mobile_money_payout_id);
        $this->assertSame(1, app(PayoutExecutionOrchestrator::class)->markTimedOut(10));

        $fresh = $payout->fresh();
        $this->assertSame(PayoutTransaction::STATUS_PROVIDER_UNKNOWN, $fresh->status);
        $this->assertNull($fresh->reservation_released_at);
        $this->assertNotNull($fresh->failure_reason);
    }
    public function test_canonical_payout_dispatches_without_a_legacy_projection(): void
    {
        config(['services.fiat_payouts.enabled' => true, 'services.campay.enabled' => true]);
        PayoutProviderConfiguration::query()->where('identifier', 'campay')->update([
            'enabled' => true,
            'is_default' => true,
        ]);

        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(), 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $userAccount = LedgerAccount::query()->create([
            'code' => 'BTC:USER:' . $user->getKey() . ':main',
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'name' => 'User BTC Liability', 'account_type' => 'liability',
            'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);
        $custodyAccount = LedgerAccount::query()->create([
            'code' => 'BTC:CUSTODY:main', 'name' => 'Bitcoin Custody Asset',
            'account_type' => 'asset', 'asset' => 'BTC', 'network' => 'main', 'status' => 'active',
        ]);

        $reference = 'AFRIK-CANONICAL-DISPATCH-' . strtoupper(fake()->unique()->lexify('??????'));
        $postedAt = now();
        $payout = PayoutTransaction::query()->create([
            'legacy_btc_mobile_money_payout_id' => null,
            'user_id' => $user->getKey(), 'wallet_id' => $wallet->id,
            'reference' => $reference, 'idempotency_key' => (string) fake()->uuid(),
            'network' => 'main', 'country_code' => 'CM', 'currency_code' => 'XAF',
            'payout_rail' => 'mobile_money', 'operator' => 'MTN',
            'recipient_reference' => '237670000000',
            'recipient_details' => ['phone' => '237670000000'],
            'wallet_source' => 'onchain', 'funding_source' => 'internal',
            'funding_status' => 'not_required', 'amount_sats' => 100_000,
            'gross_amount_minor' => 60_000, 'recipient_amount_minor' => 59_400,
            'provider_fee_minor' => 600, 'platform_fee_minor' => 0,
            'quote_snapshot' => ['test_fixture' => true],
            'status' => PayoutTransaction::STATUS_PROCESSING,
            'authorized_at' => $postedAt, 'reserved_at' => $postedAt,
            'ledger_posted_at' => $postedAt,
        ]);

        $journal = LedgerTransaction::query()->create([
            'reference' => 'btc-payout:' . $reference,
            'type' => 'btc_fiat_payout_debit', 'asset' => 'BTC', 'network' => 'main',
            'description' => 'Canonical payout debit test journal', 'metadata' => [], 'posted_at' => $postedAt,
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $journal->id, 'ledger_account_id' => $userAccount->id,
            'direction' => 'debit', 'amount_sats' => 100_000,
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $journal->id, 'ledger_account_id' => $custodyAccount->id,
            'direction' => 'credit', 'amount_sats' => 100_000,
        ]);

        $provider = new class implements PayoutProvider, PayoutRailCapabilities {
            public int $submissions = 0;
            public ?int $submittedAmount = null;
            public function identifier(): string { return 'campay'; }
            public function countries(): array { return ['CM']; }
            public function currencies(): array { return ['XAF']; }
            public function operators(): array { return ['MTN', 'ORANGE']; }
            public function rails(): array { return ['mobile_money']; }
            public function submit(array $transfer): array
            {
                $this->submissions++;
                $this->submittedAmount = (int) $transfer['amount'];
                return [
                    'provider' => 'campay', 'reference' => 'CAMPAY-CANONICAL-ONLY-1',
                    'external_reference' => $transfer['external_reference'],
                    'status' => 'PROCESSING', 'currency' => 'XAF',
                ];
            }
            public function status(string $providerReference): array { return []; }
        };
        app(PayoutProviderRegistry::class)->register($provider, replace: true);

        $orchestrator = app(PayoutExecutionOrchestrator::class);
        $this->assertTrue($orchestrator->dispatchCanonical((int) $payout->id));
        $this->assertFalse($orchestrator->dispatchCanonical((int) $payout->id));
        $fresh = $payout->fresh();
        $this->assertSame(1, $provider->submissions);
        $this->assertSame(59_400, $provider->submittedAmount, 'The provider must receive the quoted recipient amount, not the gross BTC valuation before fees.');
        $this->assertNull($fresh->legacy_btc_mobile_money_payout_id);
        $this->assertSame('campay', $fresh->provider);
        $this->assertSame('CAMPAY-CANONICAL-ONLY-1', $fresh->provider_reference);
        $this->assertNotNull($fresh->provider_submission_claimed_at);
        $this->assertSame(PayoutTransaction::STATUS_PROCESSING, $fresh->status);
    }

}
