<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table): void {
            $table->foreignId('developer_app_id')->nullable()->constrained('developer_apps')->nullOnDelete();
            $table->index(['developer_app_id', 'network', 'status'], 'wallet_address_app_network_idx');
        });

        Schema::table('bitcoin_address_generation_attempts', function (Blueprint $table): void {
            $table->foreignId('developer_app_id')->nullable()->constrained('developer_apps')->nullOnDelete();
            $table->index(['wallet_id', 'developer_app_id', 'status'], 'btc_addr_attempt_app_idx');
        });
    }

    public function down(): void
    {
        Schema::table('bitcoin_address_generation_attempts', function (Blueprint $table): void {
            $table->dropIndex('btc_addr_attempt_app_idx');
            $table->dropConstrainedForeignId('developer_app_id');
        });
        Schema::table('wallet_addresses', function (Blueprint $table): void {
            $table->dropIndex('wallet_address_app_network_idx');
            $table->dropConstrainedForeignId('developer_app_id');
        });
    }
};
