<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitcoin_collection_sessions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignUuid('owner_user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->foreignId('developer_app_id')->nullable()->constrained('developer_apps')->restrictOnDelete();
            $table->foreignId('collection_link_id')->nullable()->constrained('bitcoin_collection_links')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained('wallets')->restrictOnDelete();
            $table->foreignId('wallet_address_id')->unique()->constrained('wallet_addresses')->restrictOnDelete();
            $table->string('network', 20);
            $table->string('source', 24);
            $table->string('reference', 120)->nullable();
            $table->string('description', 500)->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('requested_amount_minor');
            $table->unsignedBigInteger('fee_amount_minor')->default(0);
            $table->unsignedBigInteger('total_amount_minor');
            $table->unsignedSmallInteger('currency_exponent')->default(2);
            $table->unsignedBigInteger('fiat_rate_milli');
            $table->string('fiat_rate_source', 120)->default('configured');
            $table->timestamp('fiat_rate_retrieved_at')->nullable();
            $table->timestamp('btc_price_retrieved_at')->nullable();
            $table->decimal('btc_usd_rate', 24, 8);
            $table->unsignedBigInteger('requested_amount_sats');
            $table->unsignedBigInteger('fee_amount_sats')->default(0);
            $table->unsignedBigInteger('total_amount_sats');
            $table->unsignedSmallInteger('fee_rate_bps')->default(0);
            $table->string('status', 30)->default('pending');
            $table->string('idempotency_key', 120);
            $table->char('request_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('first_payment_detected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('fee_settled_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_user_id', 'network', 'idempotency_key'], 'btc_collection_idempotency_unique');
            $table->unique(['owner_user_id', 'network', 'reference'], 'btc_collection_reference_unique');
            $table->index(['owner_user_id', 'status', 'created_at'], 'btc_collection_owner_status_index');
            $table->index(['status', 'expires_at'], 'btc_collection_expiry_index');
            $table->index(['wallet_id', 'network'], 'btc_collection_wallet_network_index');
            $table->index(['source', 'created_at'], 'btc_collection_source_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitcoin_collection_sessions');
    }
};
