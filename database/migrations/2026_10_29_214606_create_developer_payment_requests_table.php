<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_payment_requests', function (Blueprint $table) {
            $table->id();

            // Public identifier exposed through the Developer API.
            $table->uuid('uuid')->unique();

            $table->foreignId('developer_account_id')
                ->constrained('developer_accounts')
                ->restrictOnDelete();

            $table->foreignUuid('user_id')
                ->constrained('users', 'uuid')
                ->restrictOnDelete();

            $table->foreignId('wallet_id')
                ->constrained('wallets')
                ->restrictOnDelete();

            // Each payment request owns exactly one unique receiving address.
            $table->foreignId('wallet_address_id')
                ->unique()
                ->constrained('wallet_addresses')
                ->restrictOnDelete();

            $table->string('network', 30);

            // Requested amount, represented exclusively in satoshis.
            $table->bigInteger('amount_sats');

            // Merchant-provided reference and optional description.
            $table->string('reference', 120)->nullable();
            $table->string('description', 500)->nullable();

            // pending, detected, partially_paid, completed,
            // expired, underpaid, overpaid, review_required.
            $table->string('status', 30)->default('pending');

            // Idempotency protection for payment request creation.
            $table->string('idempotency_key', 120)->nullable();
            $table->char('request_hash', 64)->nullable();

            $table->timestamp('expires_at');

            $table->timestamp('first_payment_detected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expired_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['developer_account_id', 'network', 'idempotency_key'],
                'dev_payment_requests_idempotency_unique'
            );

            $table->unique(
                ['developer_account_id', 'network', 'reference'],
                'dev_payment_requests_reference_unique'
            );

            $table->index(
                ['user_id', 'network', 'status'],
                'dev_payment_requests_user_status_index'
            );

            $table->index(
                ['status', 'expires_at'],
                'dev_payment_requests_expiry_index'
            );

            $table->index(
                ['wallet_id', 'network'],
                'dev_payment_requests_wallet_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_payment_requests');
    }
};
