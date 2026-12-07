
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bitcoin_payouts', function (Blueprint $table) {
            $table->longText('signed_transaction_hex')->nullable();

            $table->timestamp('transaction_prepared_at')->nullable();

            $table->timestamp('broadcast_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bitcoin_payouts', function (Blueprint $table) {
            $table->dropColumn([
                'signed_transaction_hex',
                'transaction_prepared_at',
                'broadcast_attempted_at',
            ]);
        });
    }
};
