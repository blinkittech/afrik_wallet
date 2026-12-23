<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payout_provider_environments', function (Blueprint $table): void {
            $table->timestamp('last_tested_at')->nullable()->after('change_reason');
            $table->boolean('last_test_passed')->default(false)->after('last_tested_at');
            $table->char('tested_settings_hash', 64)->nullable()->after('last_test_passed');
        });
    }

    public function down(): void
    {
        Schema::table('payout_provider_environments', function (Blueprint $table): void {
            $table->dropColumn(['last_tested_at', 'last_test_passed', 'tested_settings_hash']);
        });
    }
};
