<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('developer_apps', function(Blueprint $t) {
   $t->id(); $t->foreignId('developer_account_id')->constrained()->cascadeOnDelete();
   $t->string('name',120); $t->text('description')->nullable();
   $t->string('website_url',2048)->nullable(); $t->string('callback_url',2048)->nullable();
   $t->string('status',20)->default('active'); $t->timestamps(); $t->softDeletes();
   $t->index(['developer_account_id','status']);
  });
  Schema::table('developer_api_keys', function(Blueprint $t) {
   $t->foreignId('developer_app_id')->nullable()->after('user_id')->constrained('developer_apps')->nullOnDelete();
   $t->index(['developer_app_id','network','revoked_at'],'dev_keys_app_env_idx');
  });
  Schema::table('developer_webhooks', function(Blueprint $t) {
   $t->foreignId('developer_app_id')->nullable()->after('developer_account_id')->constrained('developer_apps')->nullOnDelete();
   $t->index(['developer_app_id','network','is_active'],'dev_webhooks_app_env_idx');
  });
 }
 public function down(): void {
  Schema::table('developer_webhooks',function(Blueprint $t){$t->dropIndex('dev_webhooks_app_env_idx');$t->dropConstrainedForeignId('developer_app_id');});
  Schema::table('developer_api_keys',function(Blueprint $t){$t->dropIndex('dev_keys_app_env_idx');$t->dropConstrainedForeignId('developer_app_id');});
  Schema::dropIfExists('developer_apps');
 }
};
