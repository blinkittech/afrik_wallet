
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Extend existing API credentials.
         *
         * Existing secret keys remain valid. The publishable key
         * is nullable to support existing records.
         */
        Schema::table('developer_api_keys', function (Blueprint $table): void {
            $table->string('publishable_key', 100)
                ->nullable()
                ->unique();
        });

        /*
         * Developer webhook endpoints.
         *
         * Signing secrets must be encrypted before being saved.
         * Never store plaintext webhook signing secrets.
         */
        Schema::create('developer_webhooks', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('developer_account_id')
                ->constrained('developer_accounts')
                ->cascadeOnDelete();

            $table->string('name', 100);
            $table->string('url', 2048);

            $table->string('network', 20);

            // Laravel-encrypted signing secret.
            $table->text('signing_secret');

            // JSON array of subscribed event types.
            $table->json('events');

            $table->boolean('is_active')->default(true);

            $table->timestamp('signing_secret_rotated_at')->nullable();
            $table->timestamp('last_delivered_at')->nullable();

            $table->timestamps();

            $table->index([
                'developer_account_id',
                'network',
                'is_active',
            ]);

            $table->index([
                'developer_account_id',
                'created_at',
            ]);
        });

        /*
         * Webhook delivery queue and delivery history.
         *
         * Each record represents one event delivered to one endpoint.
         * Retry attempts update the same delivery record.
         */
        Schema::create('developer_webhook_deliveries', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('webhook_id')
                ->nullable()
                ->constrained('developer_webhooks')
                ->nullOnDelete();

            $table->uuid('event_id')->unique();

            $table->string('event_type', 120);
            $table->string('network', 20);

            // Preserve the destination even if the webhook is removed.
            $table->string('webhook_url', 2048);

            // Complete event payload.
            $table->json('payload');

            $table->string('status', 20)->default('pending');

            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);

            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->text('last_response_body')->nullable();

            $table->text('last_error')->nullable();

            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();

            $table->timestamps();

            $table->index([
                'webhook_id',
                'status',
                'created_at',
            ]);

            $table->index([
                'status',
                'next_attempt_at',
            ]);

            $table->index([
                'event_type',
                'created_at',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_webhook_deliveries');
        Schema::dropIfExists('developer_webhooks');

        Schema::table('developer_api_keys', function (Blueprint $table): void {
            $table->dropUnique(['publishable_key']);
            $table->dropColumn('publishable_key');
        });
    }
};
