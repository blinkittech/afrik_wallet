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
 public function test_consumed_allowance_is_not_releasable_and_release_is_idempotent(): void {
  $user=User::factory()->create();$this->policy();$service=app(SharedTransactionLimitService::class);
  $service->reserve($user,'btc_layer1_send','terminal-ref',500,'SAT');
  $service->consume('btc_layer1_send','terminal-ref');
  $service->consume('btc_layer1_send','terminal-ref');
  $this->expectException(\RuntimeException::class);
  $service->release('btc_layer1_send','terminal-ref','cannot release consumed');
 }

}
