<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payout_provider_environments', function (Blueprint $table): void {
            $table->boolean('active')->default(false)->after('enabled')->index();
        });
    }

    public function down(): void
    {
        Schema::table('payout_provider_environments', function (Blueprint $table): void {
            $table->dropIndex(['active']);
            $table->dropColumn('active');
        });
    }
};
