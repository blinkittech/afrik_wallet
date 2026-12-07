<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitcoin_payouts', function (Blueprint $table) {
            $table->id();

            $table->foreignUuid('user_id')
                ->constrained('users', 'uuid')
                ->restrictOnDelete();

            $table->foreignId('wallet_id')
                ->constrained('wallets')
                ->restrictOnDelete();

            $table->string('reference', 100)->unique();

            // Protects against duplicate submissions from the same client.
            $table->string('idempotency_key', 100)->nullable()->unique();

            $table->string('network', 20);
            $table->string('recipient_address', 120);

            // All monetary values are integer satoshis.
            $table->unsignedBigInteger('amount_sats');
            $table->unsignedBigInteger('fee_sats')->default(0);
            $table->unsignedBigInteger('total_debit_sats');

            // Fee estimate information. Actual fee must be reconciled later.
            $table->unsignedInteger('fee_rate_sat_vbyte')->nullable();
            $table->unsignedInteger('estimated_vbytes')->nullable();

            $table->string('status', 30)->default('pending_2fa');

            // Fresh payout authorization, not the login 2FA session.
            $table->timestamp('challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('challenge_attempts')->default(0);
            $table->timestamp('authorized_at')->nullable();

            // TOTP time-step prevents the same valid TOTP from authorizing
            // multiple payouts during its validity window.
            $table->unsignedBigInteger('authorized_totp_time_step')->nullable();

            // Reservation is active while the payout is being executed.
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('reservation_released_at')->nullable();

            // Broadcast tracking.
            $table->char('txid', 64)->nullable()->unique();
            $table->timestamp('broadcast_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedInteger('confirmations')->default(0);

            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(
                ['user_id', 'created_at'],
                'bitcoin_payouts_user_created_index'
            );

            $table->index(
                ['network', 'status'],
                'bitcoin_payouts_network_status_index'
            );

            $table->index(
                ['user_id', 'status'],
                'bitcoin_payouts_user_status_index'
            );

            $table->index(
                ['status', 'challenge_expires_at'],
                'bitcoin_payouts_challenge_expiry_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitcoin_payouts');
    }
};