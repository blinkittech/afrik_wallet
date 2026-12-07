<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('developer_webhook_deliveries', function (Blueprint $table): void {
            $table->string('source_event_key', 255)->nullable();

            $table->unique(
                ['webhook_id', 'source_event_key'],
                'developer_webhook_deliveries_source_event_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('developer_webhook_deliveries', function (Blueprint $table): void {
            $table->dropUnique(
                'developer_webhook_deliveries_source_event_unique'
            );

            $table->dropColumn('source_event_key');
        });
    }
};