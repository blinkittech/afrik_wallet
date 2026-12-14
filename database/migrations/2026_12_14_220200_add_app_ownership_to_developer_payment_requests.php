<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('developer_payment_requests', function (Blueprint $table): void {
            $table->foreignId('developer_app_id')->nullable()->after('developer_account_id')->constrained('developer_apps')->nullOnDelete();
            $table->index(['developer_app_id', 'network', 'created_at'], 'dev_payment_requests_app_idx');
        });
    }

    public function down(): void
    {
        Schema::table('developer_payment_requests', function (Blueprint $table): void {
            $table->dropIndex('dev_payment_requests_app_idx');
            $table->dropConstrainedForeignId('developer_app_id');
        });
    }
};
