<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            if (! Schema::hasColumn('wallets', 'custody_wallet_name')) {
                $table->string('custody_wallet_name', 128)->nullable()->unique();
            }
            if (! Schema::hasColumn('wallets', 'account_xpub')) {
                $table->text('account_xpub')->nullable();
            }
            if (! Schema::hasColumn('wallets', 'receive_descriptor')) {
                $table->text('receive_descriptor')->nullable();
            }
            if (! Schema::hasColumn('wallets', 'change_descriptor')) {
                $table->text('change_descriptor')->nullable();
            }
            if (! Schema::hasColumn('wallets', 'custody_wallet_status')) {
                $table->string('custody_wallet_status', 24)->nullable()->index();
            }
            if (! Schema::hasColumn('wallets', 'custody_wallet_provisioned_at')) {
                $table->timestamp('custody_wallet_provisioned_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $columns = [
                'custody_wallet_name',
                'account_xpub',
                'receive_descriptor',
                'change_descriptor',
                'custody_wallet_status',
                'custody_wallet_provisioned_at',
            ];
            foreach ($columns as $column) {
                if (Schema::hasColumn('wallets', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
