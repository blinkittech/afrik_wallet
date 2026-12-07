<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('key_prefix', 40)->unique();
            $table->char('secret_hash', 64);
            $table->string('network', 20);
            $table->json('scopes');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('developer_api_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->foreignId('api_key_id')->nullable()
                ->constrained('developer_api_keys')->nullOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('method', 10);
            $table->string('route', 190);
            $table->unsignedSmallInteger('status_code');
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index(['api_key_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_api_requests');
        Schema::dropIfExists('developer_api_keys');
    }
};
