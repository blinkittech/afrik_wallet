<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('btc_mobile_money_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('network', 20);
            $table->string('operator', 20);
            $table->string('recipient_phone', 20);
            $table->unsignedBigInteger('amount_sats');
            $table->unsignedBigInteger('btc_usd_cents');
            $table->unsignedBigInteger('usd_xaf_milli');
            $table->unsignedBigInteger('xaf_per_btc');
            $table->unsignedBigInteger('gross_xaf');
            $table->unsignedBigInteger('provider_fee_xaf')->default(0);
            $table->unsignedBigInteger('platform_fee_xaf')->default(0);
            $table->unsignedBigInteger('payout_xaf');
            $table->string('btc_price_source', 80);
            $table->string('fx_rate_source', 120);
            $table->timestamp('rate_retrieved_at')->nullable();
            $table->timestamp('quote_expires_at');
            $table->string('status', 30)->default('quoted');
            $table->timestamp('challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('challenge_attempts')->default(0);
            $table->unsignedBigInteger('authorized_totp_time_step')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('reservation_released_at')->nullable();
            $table->timestamp('submission_started_at')->nullable();
            $table->string('provider_reference', 100)->nullable()->unique();
            $table->string('provider_status', 40)->nullable();
            $table->timestamp('provider_checked_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('ledger_posted_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('provider_response')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'provider_checked_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('btc_mobile_money_payouts');
    }
};
