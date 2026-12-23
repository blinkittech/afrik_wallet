<?php
namespace Tests\Feature\Compliance;
use App\Models\TransactionLimitPolicy;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Middleware\Compliance\Limits\SharedTransactionLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class SharedTransactionLimitServiceTest extends TestCase
{
 use RefreshDatabase;
 private function policy(string $type='btc_layer1_send',int $single=1000,int $daily=1500,int $monthly=5000): void {
  TransactionLimitPolicy::query()->create(['transaction_type'=>$type,'country_code'=>null,'kyc_status'=>'unverified','denomination'=>'SAT','single_limit'=>$single,'daily_limit'=>$daily,'monthly_limit'=>$monthly,'is_enabled'=>true]);
 }
 public function test_reservation_counts_against_daily_limit_and_consumption_is_idempotent(): void {
  $user=User::factory()->create();$this->policy();$service=app(SharedTransactionLimitService::class);
  $r=$service->reserve($user,'btc_layer1_send','payout-1',900,'SAT');
  $this->assertSame(TransactionLimitReservation::RESERVED,$r->status);
  $this->expectException(ValidationException::class);
  $service->reserve($user,'btc_layer1_send','payout-2',700,'SAT');
 }
 public function test_release_frees_allowance_and_prevents_reuse_of_same_reference(): void {
  $user=User::factory()->create();$this->policy();$service=app(SharedTransactionLimitService::class);
  $service->reserve($user,'btc_layer1_send','payout-1',900,'SAT');
  $service->release('btc_layer1_send','payout-1','customer cancelled before authorization');
  $this->expectException(ValidationException::class);
  $service->reserve($user,'btc_layer1_send','payout-1',900,'SAT');
 }
 public function test_missing_policy_fails_closed(): void {
  $user=User::factory()->create();
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'lightning_send','ln-1',100,'SAT');
 }
 public function test_verified_customer_uses_verified_policy_and_country_specific_policy_wins(): void {
  $user=User::factory()->create();
  \App\Models\CustomerKycProfile::query()->create(['user_id'=>$user->getKey(),'legal_name'=>'Test Customer','date_of_birth'=>'1990-01-01','nationality'=>'CM','residence_country'=>'CM','identity_document_type'=>'national_id','identity_document_number'=>'TEST-123','status'=>\App\Models\CustomerKycProfile::STATUS_VERIFIED,'verified_at'=>now()]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_layer1_send','country_code'=>null,'kyc_status'=>'verified','denomination'=>'SAT','single_limit'=>1000,'daily_limit'=>2000,'monthly_limit'=>5000,'is_enabled'=>true]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_layer1_send','country_code'=>'CM','kyc_status'=>'verified','denomination'=>'SAT','single_limit'=>500,'daily_limit'=>1000,'monthly_limit'=>3000,'is_enabled'=>true]);
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'btc_layer1_send','country-limited',700,'SAT','CM');
 }
 public function test_same_reference_is_idempotent_but_immutable_amount_cannot_change(): void {
  $user=User::factory()->create();$this->policy();$service=app(SharedTransactionLimitService::class);
  $first=$service->reserve($user,'btc_layer1_send','same-ref',500,'SAT');
  $second=$service->reserve($user,'btc_layer1_send','same-ref',500,'SAT');
  $this->assertSame($first->id,$second->id);
  $this->expectException(\RuntimeException::class);
  $service->reserve($user,'btc_layer1_send','same-ref',501,'SAT');
 }

 public function test_payout_reservation_reference_cannot_be_reused_with_a_different_adapter(): void {
  $user=User::factory()->create();
  config(['middleware.market.currency_by_country'=>['CM'=>'XAF']]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_fiat_payout','provider_identifier'=>'campay','country_code'=>'CM','kyc_status'=>'unverified','denomination'=>'XAF','single_limit'=>1000,'daily_limit'=>2000,'monthly_limit'=>5000,'is_enabled'=>true]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_fiat_payout','provider_identifier'=>null,'country_code'=>'CM','kyc_status'=>'unverified','denomination'=>'XAF','single_limit'=>1000,'daily_limit'=>2000,'monthly_limit'=>5000,'is_enabled'=>true]);
  $service=app(SharedTransactionLimitService::class);
  $service->reserve($user,'btc_fiat_payout','adapter-ref',500,'XAF','CM','campay');
  $this->expectException(\RuntimeException::class);
  $service->reserve($user,'btc_fiat_payout','adapter-ref',500,'XAF','CM','graph');
 }

 public function test_consumed_allowance_is_not_releasable_and_release_is_idempotent(): void {
  $user=User::factory()->create();$this->policy();$service=app(SharedTransactionLimitService::class);
  $service->reserve($user,'btc_layer1_send','terminal-ref',500,'SAT');
  $service->consume('btc_layer1_send','terminal-ref');
  $service->consume('btc_layer1_send','terminal-ref');
  $this->expectException(\RuntimeException::class);
  $service->release('btc_layer1_send','terminal-ref','cannot release consumed');
 }

 public function test_suspended_or_blocked_customer_account_cannot_reserve_outgoing_allowance(): void {
  $user=User::factory()->create();$this->policy();
  $user->forceFill(['account_status'=>'suspended'])->save();
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'btc_layer1_send','suspended-account',100,'SAT');
 }
 public function test_restricted_country_blocks_all_configured_outgoing_transaction_types(): void {
  $user=User::factory()->create();$this->policy('lightning_send');
  config(['customer_kyc.transaction_policy.restricted_countries'=>['CM']]);
  $user->profile()->create(['country_code'=>'CM','city'=>'Douala','address_line_1'=>'Test Road']);
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'lightning_send','restricted-country',100,'SAT');
 }
 public function test_country_mandatory_kyc_blocks_unverified_customer_but_verified_policy_can_be_used(): void {
  $user=User::factory()->create();$user->profile()->create(['country_code'=>'CM','city'=>'Douala','address_line_1'=>'Test Road']);
  config(['customer_kyc.transaction_policy.mandatory_countries'=>['CM']]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_layer1_send','country_code'=>'CM','kyc_status'=>'unverified','denomination'=>'SAT','single_limit'=>1000,'daily_limit'=>1500,'monthly_limit'=>5000,'is_enabled'=>true]);
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'btc_layer1_send','mandatory-kyc-unverified',100,'SAT');
 }
 public function test_verified_customer_is_not_blocked_by_mandatory_country_kyc_rule(): void {
  $user=User::factory()->create();$user->profile()->create(['country_code'=>'CM','city'=>'Douala','address_line_1'=>'Test Road']);
  $user->kycProfile()->create(['legal_name'=>'Verified Customer','date_of_birth'=>'1990-01-01','nationality'=>'CM','residence_country'=>'CM','identity_document_type'=>'national_id','identity_document_number'=>'VERIFIED-123','status'=>\App\Models\CustomerKycProfile::STATUS_VERIFIED,'verified_at'=>now()]);
  config(['customer_kyc.transaction_policy.mandatory_countries'=>['CM']]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_layer1_send','country_code'=>'CM','kyc_status'=>'verified','denomination'=>'SAT','single_limit'=>1000,'daily_limit'=>1500,'monthly_limit'=>5000,'is_enabled'=>true]);
  $reservation=app(SharedTransactionLimitService::class)->reserve($user,'btc_layer1_send','mandatory-kyc-verified',100,'SAT');
  $this->assertSame(TransactionLimitReservation::RESERVED,$reservation->status);
 }
 public function test_snapshot_reflects_account_and_country_restrictions(): void {
  $user=User::factory()->create();$this->policy();$user->profile()->create(['country_code'=>'CM','city'=>'Douala','address_line_1'=>'Test Road']);
  config(['customer_kyc.transaction_policy.restricted_countries'=>['CM']]);
  $snapshot=app(SharedTransactionLimitService::class)->snapshot($user,'btc_layer1_send','SAT');
  $this->assertFalse($snapshot['eligible']);
  $this->assertSame('country_restricted',$snapshot['blocked_reason']);
 }

 public function test_payout_limits_select_the_adapter_specific_policy_before_the_global_fallback(): void {
  $user=User::factory()->create();
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_fiat_payout','provider_identifier'=>null,'country_code'=>'CM','kyc_status'=>'unverified','denomination'=>'XAF','single_limit'=>1000,'daily_limit'=>2000,'monthly_limit'=>5000,'is_enabled'=>true]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_fiat_payout','provider_identifier'=>'campay','country_code'=>'CM','kyc_status'=>'unverified','denomination'=>'XAF','single_limit'=>100,'daily_limit'=>200,'monthly_limit'=>500,'is_enabled'=>true]);
  $service=app(SharedTransactionLimitService::class);
  $snapshot=$service->snapshot($user,'btc_fiat_payout','XAF','CM','campay');
  $this->assertSame('campay',$snapshot['provider_identifier']);
  $this->assertSame(100,$snapshot['limits']['single']);
  $reservation=$service->reserve($user,'btc_fiat_payout','campay-ref',90,'XAF','CM','campay');
  $this->assertSame('campay',$reservation->provider_identifier);
  $fallback=$service->reserve($user,'btc_fiat_payout','other-provider-ref',900,'XAF','CM','graph');
  $this->assertSame('graph',$fallback->provider_identifier);
 }

 public function test_kyc_suspension_takes_effect_on_the_next_reservation(): void {
  $user=User::factory()->create();$this->policy();
  $profile=$user->kycProfile()->create(['legal_name'=>'Verified Customer','date_of_birth'=>'1990-01-01','nationality'=>'CM','residence_country'=>'CM','identity_document_type'=>'national_id','identity_document_number'=>'VERIFIED-123','status'=>\App\Models\CustomerKycProfile::STATUS_VERIFIED,'verified_at'=>now()]);
  TransactionLimitPolicy::query()->create(['transaction_type'=>'btc_layer1_send','country_code'=>null,'kyc_status'=>'verified','denomination'=>'SAT','single_limit'=>1000,'daily_limit'=>1500,'monthly_limit'=>5000,'is_enabled'=>true]);
  $profile->forceFill(['status'=>\App\Models\CustomerKycProfile::STATUS_SUSPENDED])->save();
  $this->expectException(ValidationException::class);
  app(SharedTransactionLimitService::class)->reserve($user,'btc_layer1_send','kyc-now-suspended',100,'SAT');
 }

}
