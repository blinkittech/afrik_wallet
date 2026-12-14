<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table): void {
            // Address-generation labels contain the customer UUID and a
            // durable attempt UUID. The previous 100-character column was
            // too short for the AFRIK recovery label format.
            $table->string('label', 160)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table): void {
            $table->string('label', 120)->nullable()->change();
        });
    }
};
