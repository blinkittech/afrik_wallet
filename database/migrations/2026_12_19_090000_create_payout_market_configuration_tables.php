<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payout_markets', function (Blueprint $table): void {
            $table->id();
            $table->char('country_code', 2)->unique();
            $table->string('country_name', 120);
            $table->boolean('enabled')->default(false)->index();
            $table->string('default_adapter', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->foreignUuid('changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('payout_market_currencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_market_id')->constrained('payout_markets')->cascadeOnDelete();
            $table->char('currency_code', 3);
            $table->string('currency_name', 120);
            $table->unsignedTinyInteger('minor_unit_exponent')->default(2);
            $table->boolean('enabled')->default(false)->index();
            $table->string('adapter_identifier', 64);
            $table->string('payout_rail', 40);
            $table->json('recipient_schema')->nullable();
            $table->unsignedBigInteger('minimum_payout_minor')->nullable();
            $table->unsignedBigInteger('maximum_payout_minor')->nullable();
            $table->timestamps();
            $table->unique(['payout_market_id', 'currency_code', 'adapter_identifier', 'payout_rail'], 'payout_market_currency_adapter_rail_unique');
            $table->index(['currency_code', 'enabled']);
        });

        Schema::create('payout_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_market_currency_id')->constrained('payout_market_currencies')->cascadeOnDelete();
            $table->unsignedBigInteger('rate_milli');
            $table->unsignedInteger('transaction_charge_bps')->default(0);
            $table->unsignedBigInteger('fixed_charge_minor')->default(0);
            $table->boolean('enabled')->default(false)->index();
            $table->timestamp('effective_at');
            $table->foreignUuid('changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason');
            $table->timestamps();
            $table->index(['payout_market_currency_id', 'enabled', 'effective_at'], 'payout_currency_rates_lookup_idx');
        });

        Schema::create('payout_provider_environments', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_identifier', 64);
            $table->string('environment', 16);
            $table->boolean('enabled')->default(false);
            $table->string('base_url', 500)->nullable();
            // Encrypted by the Eloquent model. Contains credentials, source account and webhook settings.
            $table->text('settings')->nullable();
            $table->foreignUuid('changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
            $table->unique(['provider_identifier', 'environment'], 'payout_provider_environment_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_provider_environments');
        Schema::dropIfExists('payout_currency_rates');
        Schema::dropIfExists('payout_market_currencies');
        Schema::dropIfExists('payout_markets');
    }
};
