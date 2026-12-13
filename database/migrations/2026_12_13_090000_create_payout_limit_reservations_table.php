<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_limit_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_id')->unique()->constrained('btc_mobile_money_payouts')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->char('country_code', 2);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 20)->default('reserved');
            $table->timestamp('reserved_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'country_code', 'currency_code', 'status', 'created_at'], 'payout_limit_usage_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_limit_reservations');
    }
};
