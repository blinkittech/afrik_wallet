<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_provider_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('identifier', 64)->unique();
            $table->boolean('enabled')->default(false)->index();
            $table->boolean('is_default')->default(false)->index();
            $table->json('countries');
            $table->json('currencies');
            $table->json('operators');
            // Encrypted by the Eloquent model. The initial rollout leaves this empty,
            // retaining current CamPay credentials in the deployment secret store.
            $table->text('settings')->nullable();
            $table->foreignUuid('changed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('change_reason')->nullable();
            $table->timestamps();
        });

        $identifier = strtolower(trim((string) config(
            'middleware.market.default_provider',
            config('services.fiat_payouts.default_provider', 'campay')
        )));
        $enabled = (bool) config('services.fiat_payouts.enabled', false)
            && (bool) config('services.campay.enabled', false);

        DB::table('payout_provider_configurations')->insert([
            'identifier' => 'campay',
            'enabled' => $enabled,
            'is_default' => $identifier === 'campay',
            'countries' => json_encode(['CM'], JSON_THROW_ON_ERROR),
            'currencies' => json_encode(['XAF'], JSON_THROW_ON_ERROR),
            'operators' => json_encode(['MTN', 'ORANGE'], JSON_THROW_ON_ERROR),
            'settings' => null,
            'changed_by' => null,
            'change_reason' => 'Initial Middleware provider catalogue migration.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // PostgreSQL enforces a single default even under concurrent admin updates.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX payout_provider_configurations_single_default_idx ON payout_provider_configurations (is_default) WHERE is_default = true');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_provider_configurations');
    }
};
