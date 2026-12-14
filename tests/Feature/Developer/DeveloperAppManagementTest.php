<?php
namespace Tests\Feature\Developer;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
class DeveloperAppManagementTest extends TestCase
{
 use RefreshDatabase;
 private function readyUser(): array {
  $u=User::factory()->create(['email_verified_at'=>now(),'profile_completed_at'=>now(),'two_factor_enabled_at'=>now()]);
  DeveloperAccount::query()->create(['user_id'=>$u->getKey(),'status'=>'active','activated_at'=>now(),'live_access_status'=>'not_requested']);
  $token=Str::random(80);$u->forceFill(['api_token_hash'=>hash('sha256',$token),'api_token_expires_at'=>now()->addDay()])->save();
  return [$u,$token];
 }
 public function test_developer_can_create_and_list_multiple_isolated_apps(): void {
  [, $token]=$this->readyUser();
  $one=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'Storefront'])->assertCreated()->json('data.id');
  $two=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'Mobile app'])->assertCreated()->json('data.id');
  $this->withToken($token)->getJson('/api/developer/apps')->assertOk()->assertJsonCount(2,'data.data');
  $this->assertNotSame($one,$two);
 }
 public function test_application_key_is_bound_to_app_and_revoked_when_app_archived(): void {
  [$user,$token]=$this->readyUser();
  $app=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'Integration'])->assertCreated()->json('data.id');
  $key=$this->withToken($token)->postJson("/api/developer/apps/{$app}/keys",['name'=>'Test key','network'=>'test','scopes'=>['wallet:read']])->assertCreated();
  $secret=$key->json('data.secret_key');
  $record=DeveloperApiKey::query()->where('developer_app_id',$app)->firstOrFail();
  $this->assertNotEmpty($secret);
  $this->assertNull($record->revoked_at);
  $this->withToken($token)->patchJson("/api/developer/apps/{$app}/status",['status'=>'archived'])->assertOk();
  $this->assertNotNull($record->fresh()->revoked_at);
  $this->withToken($secret)->getJson('/api/v1/me')->assertUnauthorized();
 }
 public function test_developer_cannot_access_another_accounts_application(): void {
  [, $token]=$this->readyUser();
  [$other,$otherToken]=$this->readyUser();
  $app=$this->withToken($otherToken)->postJson('/api/developer/apps',['name'=>'Private'])->assertCreated()->json('data.id');
  $this->withToken($token)->getJson("/api/developer/apps/{$app}")->assertNotFound();
 }
 public function test_app_key_rotation_revokes_previous_key_and_preserves_app_scope(): void {
  [, $token]=$this->readyUser();
  $app=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'Rotating integration'])->assertCreated()->json('data.id');
  $key=$this->withToken($token)->postJson("/api/developer/apps/{$app}/keys",['name'=>'Primary','network'=>'test','scopes'=>['wallet:read']])->assertCreated();
  $old=DeveloperApiKey::query()->where('developer_app_id',$app)->firstOrFail();
  $rotated=$this->withToken($token)->postJson("/api/developer/apps/{$app}/keys/{$old->id}/rotate")->assertOk();
  $this->assertNotEmpty($rotated->json('data.secret_key'));
  $this->assertNotNull($old->fresh()->revoked_at);
  $new=DeveloperApiKey::query()->where('developer_app_id',$app)->whereNull('revoked_at')->firstOrFail();
  $this->assertNotSame($old->id,$new->id);
  $this->assertSame(['wallet:read'],$new->scopes);
 }

 public function test_app_webhooks_are_isolated_and_delivery_history_is_scoped(): void {
  [, $token]=$this->readyUser();
  $one=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'App One'])->assertCreated()->json('data.id');
  $two=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'App Two'])->assertCreated()->json('data.id');
  $hookOne=$this->withToken($token)->postJson("/api/developer/apps/{$one}/webhooks",['name'=>'One hook','url'=>'https://hooks.example.com/one','network'=>'test','events'=>['payment.received']])->assertCreated()->json('data.id');
  $hookTwo=$this->withToken($token)->postJson("/api/developer/apps/{$two}/webhooks",['name'=>'Two hook','url'=>'https://hooks.example.com/two','network'=>'test','events'=>['payment.received']])->assertCreated()->json('data.id');
  $this->withToken($token)->getJson("/api/developer/apps/{$one}/webhooks")->assertOk()->assertJsonCount(1,'data.data');
  $this->withToken($token)->getJson("/api/developer/apps/{$one}/webhooks/{$hookTwo}/deliveries")->assertNotFound();
  $this->withToken($token)->getJson("/api/developer/apps/{$two}/webhooks/{$hookOne}/deliveries")->assertNotFound();
 }

 public function test_live_key_creation_is_blocked_until_compliance_approval(): void {
  [, $token]=$this->readyUser();
  $app=$this->withToken($token)->postJson('/api/developer/apps',['name'=>'Live blocked'])->assertCreated()->json('data.id');
  $this->withToken($token)->postJson("/api/developer/apps/{$app}/keys",['name'=>'Live','network'=>'live','scopes'=>['wallet:read']])->assertForbidden()->assertJsonPath('error.code','live_compliance_approval_required');
 }

}
