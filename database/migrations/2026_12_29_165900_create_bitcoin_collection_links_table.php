<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitcoin_collection_links', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignUuid('owner_user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->string('network', 20)->default('main');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedSmallInteger('currency_exponent');
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('idempotency_key', 120);
            $table->char('request_hash', 64);
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_user_id', 'idempotency_key'], 'btc_collection_links_idempotency_unique');
            $table->index(['owner_user_id', 'status', 'created_at'], 'btc_collection_links_owner_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitcoin_collection_links');
    }
};
