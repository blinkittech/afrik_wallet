<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payout_transactions', function (Blueprint $table): void {
            $table->string('provider_environment', 16)->nullable()->after('provider_status')->index();
        });
    }

    public function down(): void
    {
        Schema::table('payout_transactions', function (Blueprint $table): void {
            $table->dropIndex(['provider_environment']);
            $table->dropColumn('provider_environment');
        });
    }
};
