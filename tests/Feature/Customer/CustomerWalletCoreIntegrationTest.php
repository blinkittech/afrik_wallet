<?php

namespace Tests\Feature\Customer;

use App\Models\BitcoinTransaction;
use App\Models\CustomerAccessToken;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Notifications\CustomerVerifyEmailNotification;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class CustomerWalletCoreIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_verification_profile_totp_and_existing_wallet_ledger_are_connected(): void
    {
        // Rate limiting is tested separately. Keep this integration test focused
        // on customer authentication and existing wallet/ledger integration.
        $this->withoutMiddleware(ThrottleRequests::class);

        Notification::fake();

        $registration = $this->postJson('/api/auth/register', [
            'name' => 'AFRIK Integration Customer',
            'email' => 'integration-customer@example.test',
            'password' => 'StrongPass12345',
            'password_confirmation' => 'StrongPass12345',
        ]);

        $registration->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email_verified', false);

        $user = User::query()->where('email', 'integration-customer@example.test')->firstOrFail();
        Notification::assertSentTo($user, CustomerVerifyEmailNotification::class);

        $onboardingToken = $registration->json('data.onboarding_token');
        $headers = ['Authorization' => 'Bearer '.$onboardingToken];

        $verificationUrl = URL::temporarySignedRoute(
            'api.auth.email.verify',
            now()->addHour(),
            [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );
        $verificationPath = parse_url($verificationUrl, PHP_URL_PATH)
            .'?'.parse_url($verificationUrl, PHP_URL_QUERY);

        $this->getJson($verificationPath)
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->withHeaders($headers)->postJson('/api/auth/profile', [
            'phone_e164' => '+237670000123',
            'country_code' => 'CM',
            'city' => 'Douala',
            'address_line_1' => 'Integration Test Street',
        ])->assertOk()->assertJsonPath('success', true);

        $this->withHeaders($headers)->getJson('/api/customer/wallet')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'two_factor_required');

        $setup = $this->withHeaders($headers)->postJson('/api/auth/two-factor/setup');
        $setup->assertOk()->assertJsonStructure(['data' => ['secret', 'qr_code_data_uri']]);

        $secret = $setup->json('data.secret');
        $totp = (new Google2FA())->getCurrentOtp($secret);
        $confirmation = $this->withHeaders($headers)->postJson('/api/auth/two-factor/confirm', [
            'code' => $totp,
        ]);
        $confirmation->assertOk()->assertJsonCount(10, 'data.recovery_codes');

        $user = $user->fresh();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->hasCompletedProfile());
        $this->assertTrue($user->hasTwoFactorEnabled());

        $network = (string) config('bitcoin.network', 'testnet4');
        $wallet = Wallet::query()->create([
            'user_id' => $user->getKey(),
            'asset' => 'BTC',
            'network' => $network,
            'status' => 'active',
        ]);

        $creditedDeposit = BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->getKey(),
            'network' => $network,
            'txid' => str_repeat('a', 64),
            'vout' => 0,
            'amount_sats' => 250000,
            'confirmations' => max(1, (int) config('bitcoin.deposits.min_confirmations', 1)),
            'status' => 'credited',
            'detected_at' => now()->subMinutes(10),
            'confirmed_at' => now()->subMinutes(5),
            'credited_at' => now(),
        ]);

        BitcoinTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->getKey(),
            'network' => $network,
            'txid' => str_repeat('b', 64),
            'vout' => 1,
            'amount_sats' => 50000,
            'confirmations' => 0,
            'status' => 'confirming',
            'detected_at' => now()->subMinute(),
        ]);

        $ledgerAccount = LedgerAccount::query()->create([
            'user_id' => $user->getKey(),
            'wallet_id' => $wallet->id,
            'code' => sprintf('BTC:CUSTOMER:%s:%s', $user->getKey(), $network),
            'name' => 'Customer BTC liability',
            'account_type' => 'liability',
            'asset' => 'BTC',
            'network' => $network,
            'status' => 'active',
        ]);

        $journal = LedgerTransaction::query()->create([
            'reference' => 'integration-deposit-'.$creditedDeposit->id,
            'type' => 'bitcoin_deposit',
            'asset' => 'BTC',
            'network' => $network,
            'description' => 'Integration test credited deposit',
            'metadata' => ['txid' => $creditedDeposit->txid],
            'posted_at' => now(),
            'bitcoin_transaction_id' => $creditedDeposit->id,
        ]);

        LedgerEntry::query()->create([
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $ledgerAccount->id,
            'direction' => 'credit',
            'amount_sats' => 250000,
        ]);

        $this->withHeaders($headers)->getJson('/api/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.wallet.id', $wallet->id)
            ->assertJsonPath('data.wallet.network', $network);

        $this->withHeaders($headers)->getJson('/api/customer/wallet/balance')
            ->assertOk()
            ->assertJsonPath('data.total_balance_sats', 250000)
            ->assertJsonPath('data.available_balance_sats', 250000)
            ->assertJsonPath('data.pending_deposits_sats', 50000);

        $this->withHeaders($headers)->getJson('/api/customer/transactions?type=deposit')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonFragment(['reference' => str_repeat('a', 64)]);

        $this->withHeaders($headers)->getJson('/api/customer/deposits')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->withHeaders($headers)->getJson('/api/customer/deposits/'.$creditedDeposit->id)
            ->assertOk()
            ->assertJsonPath('data.deposit.id', $creditedDeposit->id)
            ->assertJsonPath('data.deposit.amount_sats', 250000);

        $this->withHeaders($headers)->getJson('/api/customer/transactions/deposit/'.$creditedDeposit->txid)
            ->assertOk()
            ->assertJsonPath('data.type', 'deposit')
            ->assertJsonPath('data.transaction.amount_sats', 250000);

        $address = WalletAddress::query()->create([
            'wallet_id' => $wallet->id,
            'address' => 'tb1q'.str_repeat('c', 38),
            'network' => $network,
            'address_type' => 'bech32',
            'status' => 'active',
        ]);

        $addressService = Mockery::mock(BitcoinDepositAddressService::class);
        $addressService->shouldReceive('getOrCreateAddress')
            ->once()
            ->with(Mockery::on(fn ($receivedUser) => $receivedUser->is($user)))
            ->andReturn($address);
        $this->app->instance(BitcoinDepositAddressService::class, $addressService);

        $this->withHeaders($headers)->postJson('/api/customer/wallet/address')
            ->assertOk()
            ->assertJsonPath('data.address', $address->address)
            ->assertJsonPath('data.network', $network);
    }

    public function test_customer_transaction_and_deposit_queries_never_expose_another_users_records(): void
    {
        $owner = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
        ]);
        $other = User::factory()->create([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'two_factor_enabled_at' => now(),
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
        ]);

        $plain = 'customer-isolation-token';
        $token = CustomerAccessToken::query()->create([
            'user_id' => $owner->getKey(),
            'name' => 'integration-test',
            'token_hash' => hash('sha256', $plain),
            'abilities' => ['customer'],
            'expires_at' => now()->addDay(),
        ]);

        $otherWallet = Wallet::query()->create([
            'user_id' => $other->getKey(),
            'asset' => 'BTC',
            'network' => config('bitcoin.network', 'testnet4'),
            'status' => 'active',
        ]);
        $otherDeposit = BitcoinTransaction::query()->create([
            'wallet_id' => $otherWallet->id,
            'user_id' => $other->getKey(),
            'network' => config('bitcoin.network', 'testnet4'),
            'txid' => str_repeat('d', 64),
            'vout' => 0,
            'amount_sats' => 100000,
            'confirmations' => 1,
            'status' => 'credited',
            'detected_at' => now(),
            'credited_at' => now(),
        ]);

        $headers = ['Authorization' => 'Bearer '.$token->id.'|'.$plain];

        $this->withHeaders($headers)->getJson('/api/customer/deposits')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 0)
            ->assertJsonMissing(['id' => $otherDeposit->id]);

        $this->withHeaders($headers)->getJson('/api/customer/deposits/'.$otherDeposit->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'deposit_not_found');
    }
}
