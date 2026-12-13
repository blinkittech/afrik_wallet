<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_risk_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_id')->unique()->constrained('btc_mobile_money_payouts')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->char('country_code', 2);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedSmallInteger('risk_score')->default(0);
            $table->string('decision', 40);
            $table->string('status', 40)->default('pending_review');
            $table->jsonb('reasons')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'country_code', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_risk_assessments');
    }
};
