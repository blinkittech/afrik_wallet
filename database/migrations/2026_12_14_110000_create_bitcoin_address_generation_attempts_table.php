<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitcoin_address_generation_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')
                ->constrained('wallets')
                ->restrictOnDelete();
            $table->foreignUuid('user_id')
                ->constrained('users', 'uuid')
                ->restrictOnDelete();
            $table->string('network', 20);
            $table->string('label', 120)->unique();
            $table->string('address', 100)->nullable()->unique();
            $table->string('status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['wallet_id', 'status']);
            $table->index(['network', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitcoin_address_generation_attempts');
    }
};
