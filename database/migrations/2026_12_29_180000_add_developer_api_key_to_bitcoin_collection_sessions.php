<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bitcoin_collection_sessions', function (Blueprint $table): void {
            $table->foreignId('developer_api_key_id')
                ->nullable()
                ->after('developer_app_id')
                ->constrained('developer_api_keys')
                ->restrictOnDelete();

            $table->index(['developer_api_key_id', 'network'], 'btc_collection_key_network_index');
        });
    }

    public function down(): void
    {
        Schema::table('bitcoin_collection_sessions', function (Blueprint $table): void {
            $table->dropIndex('btc_collection_key_network_index');
            $table->dropConstrainedForeignId('developer_api_key_id');
        });
    }
};
