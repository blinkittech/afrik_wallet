<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_lightning_api_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('developer_account_id')->constrained('developer_accounts')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained('developer_api_keys')->nullOnDelete();
            $table->string('operation', 32);
            $table->char('idempotency_hash', 64);
            $table->char('request_hash', 64);
            $table->uuid('reference')->unique();
            $table->string('status', 20)->default('initiating');
            $table->foreignId('lightning_payment_id')->nullable()->constrained('lightning_payments')->nullOnDelete();
            $table->string('failure_code', 80)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['developer_account_id', 'operation', 'idempotency_hash'],
                'developer_lightning_idempotency_unique'
            );
            $table->index(['user_id', 'operation', 'status'], 'developer_lightning_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_lightning_api_requests');
    }
};
