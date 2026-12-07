<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->string('lightning_payment_hash', 64)->nullable()->unique();
            $table->text('lightning_payment_request')->nullable();
            $table->unsignedBigInteger('lightning_amount_msat')->nullable();
            $table->string('lightning_invoice_state', 30)->nullable()->index();
            $table->timestamp('lightning_expires_at')->nullable();
            $table->timestamp('lightning_settled_at')->nullable();
            $table->text('lightning_failure_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->dropUnique(['lightning_payment_hash']);
            $table->dropIndex(['lightning_invoice_state']);
            $table->dropColumn([
                'lightning_payment_hash', 'lightning_payment_request',
                'lightning_amount_msat', 'lightning_invoice_state',
                'lightning_expires_at', 'lightning_settled_at',
                'lightning_failure_reason',
            ]);
        });
    }
};
