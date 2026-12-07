<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bitcoin_payouts', function (Blueprint $table) {
            $table->timestamp('ledger_posted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bitcoin_payouts', function (Blueprint $table) {
            $table->dropColumn('ledger_posted_at');
        });
    }
};