<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('developer_payment_requests', function (Blueprint $table) {
            $table->timestamp('payment_received_at')
                ->nullable()
                ->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('developer_payment_requests', function (Blueprint $table) {
            $table->dropColumn('payment_received_at');
        });
    }
};