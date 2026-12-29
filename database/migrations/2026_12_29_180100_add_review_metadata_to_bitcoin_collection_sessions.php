<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bitcoin_collection_sessions', function (Blueprint $table): void {
            $table->timestamp('reviewed_at')->nullable()->after('fee_settled_at');
            $table->foreignUuid('reviewed_by')->nullable()->after('reviewed_at')
                ->constrained('users', 'uuid')->nullOnDelete();
            $table->string('review_note', 1000)->nullable()->after('reviewed_by');
            $table->index(['status', 'reviewed_at'], 'btc_collection_review_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('bitcoin_collection_sessions', function (Blueprint $table): void {
            $table->dropIndex('btc_collection_review_status_index');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['reviewed_at', 'review_note']);
        });
    }
};
