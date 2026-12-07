
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('developer_api_keys', 'lightning_network')) {
            Schema::table('developer_api_keys', function (Blueprint $table): void {
                $table->string('lightning_network', 24)
                    ->nullable()
                    ->after('network');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('developer_api_keys', 'lightning_network')) {
            Schema::table('developer_api_keys', function (Blueprint $table): void {
                $table->dropColumn('lightning_network');
            });
        }
    }
};
