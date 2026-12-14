<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('transaction_limit_policies',function(Blueprint $t){
   $t->id();$t->string('transaction_type',40);$t->string('country_code',2)->nullable();
   $t->string('kyc_status',20);$t->string('denomination',20);
   $t->unsignedBigInteger('single_limit');$t->unsignedBigInteger('daily_limit');$t->unsignedBigInteger('monthly_limit');
   $t->boolean('is_enabled')->default(true);$t->timestamp('effective_from')->nullable();$t->timestamp('effective_until')->nullable();$t->timestamps();
   $t->index(['transaction_type','country_code','kyc_status','denomination','is_enabled'],'txn_limit_policy_lookup');
  });
  Schema::create('transaction_limit_reservations',function(Blueprint $t){
   $t->id();$t->uuid('user_id');$t->string('transaction_type',40);$t->string('transaction_reference',100);
   $t->string('country_code',2)->nullable();$t->string('kyc_status',20);$t->string('denomination',20);
   $t->unsignedBigInteger('amount');$t->string('status',20)->default('reserved');
   $t->timestamp('reserved_at');$t->timestamp('consumed_at')->nullable();$t->timestamp('released_at')->nullable();$t->string('release_reason',500)->nullable();$t->timestamps();
   $t->unique(['transaction_type','transaction_reference'],'txn_limit_reservation_ref_unique');
   $t->index(['user_id','transaction_type','denomination','status','created_at'],'txn_limit_usage_lookup');
   $t->foreign('user_id')->references('uuid')->on('users')->cascadeOnDelete();
  });
 }
 public function down(): void {Schema::dropIfExists('transaction_limit_reservations');Schema::dropIfExists('transaction_limit_policies');}
};
