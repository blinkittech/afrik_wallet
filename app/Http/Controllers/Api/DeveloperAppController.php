<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\DeveloperApp;
use App\Models\DeveloperApiKey;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperApiScopeCatalog;
use App\Services\Developer\DeveloperEnvironmentConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
class DeveloperAppController extends Controller
{
 public function scopes(): JsonResponse {
  return response()->json(['success'=>true,'data'=>array_map(
   static fn(string $scope,array $definition): array => ['scope'=>$scope]+$definition,
   array_keys(DeveloperApiScopeCatalog::all()),
   array_values(DeveloperApiScopeCatalog::all())
  )]);
 }
 public function index(Request $r): JsonResponse {
  $a=$this->account($r); $apps=$a->apps()->latest('id')->paginate(50); $apps->through(fn($app)=>$this->present($app)); return response()->json(['success'=>true,'data'=>$apps]);
 }
 public function store(Request $r, ActivityLogger $log): JsonResponse {
  $a=$this->account($r);
  $d=$r->validate(['name'=>['required','string','max:120'],'description'=>['nullable','string','max:5000'],'website_url'=>['nullable','url:https','max:2048'],'callback_url'=>['nullable','url:https','max:2048']]);
  $app=DB::transaction(function () use ($a,$d,$r,$log): DeveloperApp {
   $app=$a->apps()->create($d+['status'=>DeveloperApp::STATUS_ACTIVE]);
   $log->log('developer.app.created',$r->user(),'Developer application created.',['app_id'=>$app->id,'before'=>null,'after'=>$app->only(['name','description','website_url','callback_url','status'])],$r);
   return $app;
  },3);
  return response()->json(['success'=>true,'data'=>$this->present($app)],201);
 }
 public function show(Request $r,int $app): JsonResponse { return response()->json(['success'=>true,'data'=>$this->present($this->account($r)->apps()->whereKey($app)->firstOrFail())]); }
 public function update(Request $r,int $app,ActivityLogger $log): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  abort_if($record->status===DeveloperApp::STATUS_ARCHIVED,409,'Archived applications cannot be edited.');
  $d=$r->validate(['name'=>['sometimes','required','string','max:120'],'description'=>['sometimes','nullable','string','max:5000'],'website_url'=>['sometimes','nullable','url:https','max:2048'],'callback_url'=>['sometimes','nullable','url:https','max:2048']]);
  $before=$record->only(['name','description','website_url','callback_url']);
  DB::transaction(function() use($record,$d,$r,$log,$before): void {
   $record->fill($d)->save();
   $after=$record->only(['name','description','website_url','callback_url']);
   $log->log('developer.app.updated',$r->user(),'Developer application settings updated.',['app_id'=>$record->id,'before'=>$before,'after'=>$after],$r);
  },3);
  return response()->json(['success'=>true,'data'=>$this->present($record->fresh())]);
 }
 public function status(Request $r,int $app,ActivityLogger $log): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  $d=$r->validate(['status'=>['required',Rule::in([DeveloperApp::STATUS_ACTIVE,DeveloperApp::STATUS_INACTIVE,DeveloperApp::STATUS_ARCHIVED])]]);
  if($record->status===DeveloperApp::STATUS_ARCHIVED && $d['status']!==DeveloperApp::STATUS_ARCHIVED) abort(409,'Archived applications cannot be reactivated. Create a new application.');
  DB::transaction(function() use($record,$d,$r,$log){$before=['status'=>$record->status];$record->status=$d['status'];$record->save();if($d['status']===DeveloperApp::STATUS_ARCHIVED){
    $record->apiKeys()->whereNull('revoked_at')->update(['revoked_at'=>now()]);
    $record->webhooks()->update(['is_active'=>false]);
   }$log->log('developer.app.status_changed',$r->user(),'Developer application status changed.',['app_id'=>$record->id,'before'=>$before,'after'=>['status'=>$record->status,'active_keys_revoked'=>$d['status']===DeveloperApp::STATUS_ARCHIVED,'webhooks_disabled'=>$d['status']===DeveloperApp::STATUS_ARCHIVED]],$r);},3);
  return response()->json(['success'=>true,'data'=>['id'=>$record->id,'status'=>$d['status']]]);
 }
 public function usage(Request $r,int $app): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  $keys=$record->apiKeys()->pluck('id');
  $query=\App\Models\DeveloperApiRequest::query()->whereIn('api_key_id',$keys);
  $total=(clone $query)->count();
  $byStatus=(clone $query)->selectRaw('status_code, count(*) as total')->groupBy('status_code')->orderBy('status_code')->get();
  $recent=(clone $query)->latest('created_at')->limit(20)->get(['request_id','method','route','status_code','duration_ms','created_at']);
  return response()->json(['success'=>true,'data'=>['total_requests'=>$total,'by_status'=>$byStatus,'recent_requests'=>$recent]]);
 }
 public function keys(Request $r,int $app): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  $environments=app(DeveloperEnvironmentConfigurationService::class);
  $keys=$record->apiKeys()->latest('id')->get()->map(function($k) use ($record,$environments) {
   $environment=$k->network==='main'?'live':'sandbox';
   $available=$environments->isAvailable($environment);
   $status=$k->revoked_at!==null?'revoked':(!$record->isUsable()?'app_inactive':(($k->expires_at && $k->expires_at->isPast())?'expired':(!$available?'environment_unavailable':'active')));
   return ['id'=>$k->id,'name'=>$k->name,'key_prefix'=>$k->key_prefix,'publishable_key'=>$k->publishable_key,'network'=>$k->network,'lightning_network'=>$k->lightning_network,'environment'=>$k->network==='main'?'live':'test','scopes'=>$k->scopes,'status'=>$status,'environment_available'=>$available,'last_used_at'=>$k->last_used_at?->toIso8601String(),'expires_at'=>$k->expires_at?->toIso8601String(),'revoked_at'=>$k->revoked_at?->toIso8601String()];
  });
  return response()->json(['success'=>true,'data'=>$keys]);
 }
 public function createKey(Request $r,int $app,ActivityLogger $log,DeveloperEnvironmentConfigurationService $environments): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  abort_unless($record->isUsable(),403,'Application is inactive.');
  $account=$record->developerAccount;
  $d=$r->validate(['name'=>['required','string','max:100'],'network'=>['required',Rule::in(['test','live'])],'scopes'=>['required','array','min:1'],'scopes.*'=>['required','string','distinct',Rule::in(DeveloperApiScopeCatalog::keys())],'expires_at'=>['nullable','date','after:now']]);
  $isLive=$d['network']==='live';
  if($isLive&&!$account->canUseLiveApi()) return response()->json(['success'=>false,'error'=>['code'=>'live_compliance_approval_required','message'=>'Live keys require approved compliance access.']],403);
  $network=$isLive?'main':'testnet4';
  if (!$environments->isAvailable($isLive ? 'live' : 'sandbox')) return response()->json(['success'=>false,'error'=>['code'=>'developer_network_unavailable','message'=>'The requested developer environment is disabled or its assigned Bitcoin network is not configured and enabled on AFRIK.']],409);
  $secret=bin2hex(random_bytes(32)); $identifier=bin2hex(random_bytes(8)); $environment=$isLive?'live':'test'; $prefix='afrik_'.$environment.'_sk_'.$identifier;
  $key=DB::transaction(function () use ($record,$r,$d,$prefix,$environment,$identifier,$secret,$network,$isLive,$log): DeveloperApiKey {
   $key=$record->apiKeys()->create(['user_id'=>$r->user()->getKey(),'name'=>$d['name'],'key_prefix'=>$prefix,'publishable_key'=>'afrik_'.$environment.'_pk_'.$identifier,'secret_hash'=>hash('sha256',$secret),'network'=>$network,'lightning_network'=>$isLive?'mainnet':'testnet4','scopes'=>array_values(array_unique($d['scopes'])),'expires_at'=>$d['expires_at']??now()->addDays(90)]);
   $log->log('developer.app.key_created',$r->user(),'Application API key created.',['app_id'=>$record->id,'api_key_id'=>$key->id,'before'=>null,'after'=>['name'=>$key->name,'network'=>$key->network,'environment'=>$environment,'scopes'=>$key->scopes,'expires_at'=>$key->expires_at?->toIso8601String()]],$r);
   return $key;
  },3);
  return response()->json(['success'=>true,'message'=>'Copy the secret now. It is never displayed again.','data'=>['id'=>$key->id,'name'=>$key->name,'publishable_key'=>$key->publishable_key,'secret_key'=>$prefix.'.'.$secret,'network'=>$key->network,'lightning_network'=>$key->lightning_network,'environment'=>$environment,'scopes'=>$key->scopes,'expires_at'=>$key->expires_at?->toIso8601String()]],201);
 }


 public function updateKey(Request $r,int $app,int $key,ActivityLogger $log): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  abort_unless($record->isUsable(),403,'Application is inactive.');
  $apiKey=$record->apiKeys()->whereKey($key)->firstOrFail();
  abort_if($apiKey->revoked_at!==null,409,'A revoked key cannot be modified.');
  $d=$r->validate(['scopes'=>['sometimes','required','array','min:1'],'scopes.*'=>['required','string','distinct',Rule::in(DeveloperApiScopeCatalog::keys())],'expires_at'=>['sometimes','nullable','date','after:now']]);
  if($apiKey->network==='main'&&!$record->developerAccount->canUseLiveApi()) return response()->json(['success'=>false,'error'=>['code'=>'live_compliance_approval_required','message'=>'Live key changes require approved compliance access.']],403);
  $before=$apiKey->only(['scopes','expires_at']);
  DB::transaction(function() use($apiKey,$d,$r,$log,$record,$before): void {
   $apiKey->fill($d)->save();
   $log->log('developer.app.key_updated',$r->user(),'Application API key scopes or expiry were updated.',['app_id'=>$record->id,'api_key_id'=>$apiKey->id,'before'=>$before,'after'=>$apiKey->only(['scopes','expires_at'])],$r);
  },3);
  return response()->json(['success'=>true,'data'=>['id'=>$apiKey->id,'scopes'=>$apiKey->scopes,'expires_at'=>$apiKey->expires_at?->toIso8601String()]]);
 }

 public function rotateKey(Request $r,int $app,int $key,ActivityLogger $log,DeveloperEnvironmentConfigurationService $environments): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  abort_unless($record->isUsable(),403,'Application is inactive.');
  $old=$record->apiKeys()->whereKey($key)->firstOrFail();
  abort_if($old->revoked_at!==null || ($old->expires_at && $old->expires_at->isPast()),409,'Only active, unexpired keys can be rotated.');
  $account=$record->developerAccount;
  if($old->network==='main'&&!$account->canUseLiveApi()) return response()->json(['success'=>false,'error'=>['code'=>'live_compliance_approval_required','message'=>'Live key rotation requires approved compliance access.']],403);
  if(!$environments->isAvailable($old->network==='main'?'live':'sandbox')) return response()->json(['success'=>false,'error'=>['code'=>'developer_environment_unavailable','message'=>'The key environment is disabled or its assigned Bitcoin network is not ready.']],409);
  $environment=$old->network==='main'?'live':'test';
  $identifier=bin2hex(random_bytes(8)); $prefix='afrik_'.$environment.'_sk_'.$identifier; $secret=bin2hex(random_bytes(32));
  $replacement=DB::transaction(function()use($record,$old,$r,$log,$prefix,$secret,$identifier,$environment){
   $old->forceFill(['revoked_at'=>now()])->save();
   $new=$record->apiKeys()->create(['user_id'=>$r->user()->getKey(),'name'=>$old->name,'key_prefix'=>$prefix,'publishable_key'=>'afrik_'.$environment.'_pk_'.$identifier,'secret_hash'=>hash('sha256',$secret),'network'=>$old->network,'lightning_network'=>$old->lightning_network,'scopes'=>$old->scopes,'expires_at'=>$old->expires_at]);
   $log->log('developer.app.key_rotated',$r->user(),'Application API key rotated.',['app_id'=>$record->id,'old_key_id'=>$old->id,'new_key_id'=>$new->id,'network'=>$new->network],$r);
   return $new;
  },3);
  return response()->json(['success'=>true,'message'=>'Key rotated. Copy the new secret now. It will not be shown again.','data'=>['id'=>$replacement->id,'name'=>$replacement->name,'publishable_key'=>$replacement->publishable_key,'secret_key'=>$prefix.'.'.$secret,'network'=>$replacement->network,'lightning_network'=>$replacement->lightning_network,'scopes'=>$replacement->scopes,'expires_at'=>$replacement->expires_at?->toIso8601String()]]);
 }

 public function revokeKey(Request $r,int $app,int $key,ActivityLogger $log): JsonResponse {
  $record=$this->account($r)->apps()->whereKey($app)->firstOrFail();
  $apiKey=$record->apiKeys()->whereKey($key)->firstOrFail();
  if($apiKey->revoked_at===null){
   DB::transaction(function()use($apiKey,$record,$r,$log){$before=['revoked_at'=>null,'usable'=>$apiKey->isUsable()];$apiKey->forceFill(['revoked_at'=>now()])->save();$log->log('developer.app.key_revoked',$r->user(),'Application API key revoked.',['app_id'=>$record->id,'api_key_id'=>$apiKey->id,'network'=>$apiKey->network,'before'=>$before,'after'=>['revoked_at'=>$apiKey->revoked_at?->toIso8601String(),'usable'=>false]],$r);},3);
  }
  return response()->json(['success'=>true,'data'=>['id'=>$apiKey->id,'revoked_at'=>$apiKey->fresh()->revoked_at?->toIso8601String()]]);
 }

 private function account(Request $r) {
  $a=$r->user()->developerAccount;
  abort_unless($a&&$a->isActive(),403,'An active Developer Mode account is required.');
  return $a;
 }
 private function present(DeveloperApp $a): array { $activeKey = fn($query) => $query->whereNull('revoked_at')->where(fn($q) => $q->whereNull('expires_at')->orWhere('expires_at','>',now())); $environments=app(DeveloperEnvironmentConfigurationService::class); return ['id'=>$a->id,'name'=>$a->name,'description'=>$a->description,'website_url'=>$a->website_url,'callback_url'=>$a->callback_url,'status'=>$a->status,'environment_status'=>['test'=> $environments->isAvailable('sandbox') && $a->isUsable() && $a->apiKeys()->where('network','!=','main')->where($activeKey)->exists(),'live'=> $environments->isAvailable('live') && $a->isUsable() && $a->apiKeys()->where('network','main')->where($activeKey)->exists() && $a->developerAccount->canUseLiveApi()],'environment_availability'=>['test'=>$environments->status('sandbox'),'live'=>$environments->status('live')],'created_at'=>$a->created_at?->toIso8601String(),'api_keys_count'=>$a->apiKeys()->count(),'webhooks_count'=>$a->webhooks()->count()]; }
}
