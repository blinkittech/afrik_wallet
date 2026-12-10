
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->foreignUuid('user_id')
                ->after('id')
                ->constrained('users', 'uuid')
                ->cascadeOnDelete();

            $table->string('asset', 10)->default('BTC');
            $table->string('network', 20)->default('testnet4');
            $table->string('status', 20)->default('active');

            $table->unique(
                ['user_id', 'asset', 'network'],
                'wallets_user_asset_network_unique'
            );
        });

        Schema::table('wallet_addresses', function (Blueprint $table) {
            $table->foreignId('wallet_id')
                ->after('id')
                ->constrained('wallets')
                ->cascadeOnDelete();

            $table->string('address', 100)->unique();
            $table->string('network', 20);
            $table->string('address_type', 30)->default('bech32');
            $table->string('label', 100)->nullable();
            $table->string('script_pub_key', 200)->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_used')->default(false);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();

            $table->index(
                ['wallet_id', 'status'],
                'wallet_addresses_wallet_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table) {
            $table->dropIndex('wallet_addresses_wallet_status_index');
            $table->dropUnique(['address']);
            $table->dropConstrainedForeignId('wallet_id');

            $table->dropColumn([
                'address',
                'network',
                'address_type',
                'label',
                'script_pub_key',
                'status',
                'is_used',
                'first_seen_at',
                'last_seen_at',
            ]);
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->dropUnique('wallets_user_asset_network_unique');
            $table->dropConstrainedForeignId('user_id');

            $table->dropColumn([
                'asset',
                'network',
                'status',
            ]);
        });
    }
};
