<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();

            $table->string('ip_address', 45)->unique();
            $table->text('reason')->nullable();

            $table->foreignUuid('blocked_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->index(['is_active', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');
    }
};