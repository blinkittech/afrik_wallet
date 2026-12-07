<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('developer_webhook_deliveries', function (Blueprint $table): void {
            $table->timestamp('queued_at')
                ->nullable()
                ->after('next_attempt_at');

            $table->index(
                ['status', 'queued_at'],
                'developer_webhook_deliveries_status_queued_at_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('developer_webhook_deliveries', function (Blueprint $table): void {
            $table->dropIndex(
                'developer_webhook_deliveries_status_queued_at_index'
            );

            $table->dropColumn('queued_at');
        });
    }
};
