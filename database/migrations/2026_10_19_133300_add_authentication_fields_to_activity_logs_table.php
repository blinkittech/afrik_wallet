
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->string('event', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->jsonb('metadata')->nullable();
        });

        // Preserve historical activity records.
        DB::table('activity_logs')
            ->whereNull('event')
            ->update(['event' => 'legacy']);

        // Enforce the required event constraint after backfilling.
        DB::statement(
            'ALTER TABLE activity_logs ALTER COLUMN event SET NOT NULL'
        );

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->index(['user_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropIndex(['event', 'created_at']);
            $table->dropConstrainedForeignId('user_id');

            $table->dropColumn([
                'event',
                'description',
                'ip_address',
                'user_agent',
                'metadata',
            ]);
        });
    }
};
