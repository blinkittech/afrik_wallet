<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 150)->unique();
            $table->string('type', 50);
            $table->string('asset', 10)->default('BTC');
            $table->string('network', 20);
            $table->string('description', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'asset', 'network']);
        });

        Schema::create('bitcoin_scan_states', function (Blueprint $table) {
            $table->id();
            $table->string('network', 20)->unique();
            $table->char('last_block_hash', 64)->nullable();
            $table->unsignedBigInteger('last_block_height')->nullable();
            $table->timestamp('last_scanned_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        // Extend the existing bitcoin_transactions table.
        Schema::table('bitcoin_transactions', function (Blueprint $table) {
            $table->foreignId('wallet_id')
                ->nullable()
                ->constrained('wallets')
                ->restrictOnDelete();

            $table->foreignId('wallet_address_id')
                ->nullable()
                ->constrained('wallet_addresses')
                ->restrictOnDelete();

            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users', 'uuid')
                ->restrictOnDelete();

            $table->string('network', 20);
            $table->char('txid', 64);
            $table->unsignedInteger('vout');
            $table->unsignedBigInteger('amount_sats');

            $table->unsignedInteger('confirmations')->default(0);
            $table->char('block_hash', 64)->nullable();
            $table->unsignedBigInteger('block_height')->nullable();

            $table->string('status', 30)->default('detected');

            $table->timestamp('detected_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('credited_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();

            $table->json('metadata')->nullable();

            $table->unique(
                ['network', 'txid', 'vout'],
                'bitcoin_transactions_network_txid_vout_unique'
            );

            $table->index(
                ['network', 'status'],
                'bitcoin_transactions_network_status_index'
            );

            $table->index(
                ['user_id', 'created_at'],
                'bitcoin_transactions_user_created_index'
            );
        });

        // Extend the existing ledger_accounts table.
        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users', 'uuid')
                ->restrictOnDelete();

            $table->foreignId('wallet_id')
                ->nullable()
                ->constrained('wallets')
                ->restrictOnDelete();

            $table->string('code', 120)->unique();
            $table->string('name', 150);
            $table->string('account_type', 40);
            $table->string('asset', 10)->default('BTC');
            $table->string('network', 20)->nullable();
            $table->string('status', 20)->default('active');

            $table->index(
                ['user_id', 'asset', 'network'],
                'ledger_accounts_user_asset_network_index'
            );
        });

        // Extend the existing ledger_entries table.
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('ledger_transaction_id')
                ->constrained('ledger_transactions')
                ->restrictOnDelete();

            $table->foreignId('ledger_account_id')
                ->constrained('ledger_accounts')
                ->restrictOnDelete();

            $table->string('direction', 10);
            $table->unsignedBigInteger('amount_sats');

            $table->index(
                ['ledger_account_id', 'id'],
                'ledger_entries_account_id_index'
            );

            $table->index(
                ['ledger_transaction_id', 'direction'],
                'ledger_entries_transaction_direction_index'
            );
        });

        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->foreignId('bitcoin_transaction_id')
                ->nullable()
                ->unique()
                ->constrained('bitcoin_transactions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bitcoin_transaction_id');
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex('ledger_entries_account_id_index');

            $table->dropIndex(
                'ledger_entries_transaction_direction_index'
            );

            $table->dropConstrainedForeignId('ledger_transaction_id');
            $table->dropConstrainedForeignId('ledger_account_id');

            $table->dropColumn([
                'direction',
                'amount_sats',
            ]);
        });

        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->dropIndex(
                'ledger_accounts_user_asset_network_index'
            );

            $table->dropUnique(['code']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('wallet_id');

            $table->dropColumn([
                'code',
                'name',
                'account_type',
                'asset',
                'network',
                'status',
            ]);
        });

        Schema::table('bitcoin_transactions', function (Blueprint $table) {
            $table->dropIndex(
                'bitcoin_transactions_network_status_index'
            );

            $table->dropIndex(
                'bitcoin_transactions_user_created_index'
            );

            $table->dropUnique(
                'bitcoin_transactions_network_txid_vout_unique'
            );

            $table->dropConstrainedForeignId('wallet_id');
            $table->dropConstrainedForeignId('wallet_address_id');
            $table->dropConstrainedForeignId('user_id');

            $table->dropColumn([
                'network',
                'txid',
                'vout',
                'amount_sats',
                'confirmations',
                'block_hash',
                'block_height',
                'status',
                'detected_at',
                'confirmed_at',
                'credited_at',
                'last_seen_at',
                'metadata',
            ]);
        });

        Schema::dropIfExists('bitcoin_scan_states');
        Schema::dropIfExists('ledger_transactions');
    }
};
