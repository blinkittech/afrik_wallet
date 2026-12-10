<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lightning_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignUuid('user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained()->restrictOnDelete();

            $table->string('reference', 80)->unique();
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->string('network', 20);
            $table->string('direction', 10);
            $table->char('payment_hash', 64)->unique();
            $table->text('payment_request');

            $table->unsignedBigInteger('amount_sats');
            $table->unsignedBigInteger('amount_msat');
            $table->unsignedBigInteger('fee_limit_sats')->default(0);
            $table->unsignedBigInteger('fee_sats')->default(0);
            $table->unsignedBigInteger('total_debit_sats')->default(0);

            $table->string('status', 24)->default('pending');

            $table->timestamp('expires_at')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('reservation_released_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('ledger_posted_at')->nullable();
            $table->timestamp('challenge_expires_at')->nullable();

            $table->unsignedBigInteger('authorized_totp_time_step')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(
                ['user_id', 'network', 'direction', 'created_at'],
                'lightning_payments_user_history_idx'
            );

            $table->index(
                ['status', 'direction', 'expires_at'],
                'lightning_payments_reconcile_idx'
            );

            $table->index(
                ['user_id', 'network', 'status', 'reserved_at'],
                'lightning_payments_reservation_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lightning_payments');
    }
};
