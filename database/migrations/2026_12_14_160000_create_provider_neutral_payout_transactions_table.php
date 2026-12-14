<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('legacy_btc_mobile_money_payout_id')->nullable()->unique()
                ->constrained('btc_mobile_money_payouts')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users', 'uuid')->restrictOnDelete();
            $table->foreignId('wallet_id')->nullable()->constrained('wallets')->restrictOnDelete();

            $table->string('reference', 64)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('network', 24);
            $table->char('country_code', 2);
            $table->char('currency_code', 3);
            $table->string('payout_rail', 40);
            $table->string('operator', 60)->nullable();
            $table->string('recipient_reference', 160)->nullable();
            $table->json('recipient_details')->nullable();

            $table->string('wallet_source', 24)->default('onchain');
            $table->string('funding_source', 24)->default('internal');
            $table->string('funding_status', 64)->default('not_required')->index();
            $table->json('funding_metadata')->nullable();

            $table->unsignedBigInteger('amount_sats');
            $table->unsignedBigInteger('gross_amount_minor');
            $table->unsignedBigInteger('recipient_amount_minor');
            $table->unsignedBigInteger('provider_fee_minor')->default(0);
            $table->unsignedBigInteger('platform_fee_minor')->default(0);
            $table->json('quote_snapshot')->nullable();
            $table->timestamp('rate_retrieved_at')->nullable();
            $table->timestamp('quote_expires_at')->nullable();

            $table->string('status', 40)->default('quoted')->index();
            $table->timestamp('challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('challenge_attempts')->default(0);
            $table->unsignedBigInteger('authorized_totp_time_step')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('reservation_released_at')->nullable();

            $table->string('provider', 40)->nullable()->index();
            $table->string('provider_reference', 120)->nullable()->unique();
            $table->string('provider_status', 60)->nullable();
            $table->timestamp('provider_submission_claimed_at')->nullable();
            $table->timestamp('provider_checked_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('ledger_posted_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('provider_response')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at'], 'payout_tx_user_created_idx');
            $table->index(['country_code', 'currency_code', 'payout_rail'], 'payout_tx_corridor_idx');
            $table->index(['status', 'provider_checked_at'], 'payout_tx_status_provider_check_idx');
            $table->index(['user_id', 'status'], 'payout_tx_user_status_idx');
        });

        // The generic funding state must accommodate descriptive, stable codes
        // introduced by the Lightning and on-chain funding workflows.
        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->string('funding_status', 64)->default('not_required')->change();
        });

        // Backfill a shadow, provider-neutral representation. The existing
        // payout workflow remains authoritative until later service cutover.
        DB::table('btc_mobile_money_payouts')->orderBy('id')->chunkById(250, function ($rows): void {
            foreach ($rows as $legacy) {
                $currency = 'XAF';
                $quoteSnapshot = [
                    'legacy_quote' => true,
                    'btc_usd_cents' => $legacy->btc_usd_cents,
                    'usd_xaf_milli' => $legacy->usd_xaf_milli,
                    'xaf_per_btc' => $legacy->xaf_per_btc,
                    'btc_price_source' => $legacy->btc_price_source,
                    'fx_rate_source' => $legacy->fx_rate_source,
                    'input_mode' => $legacy->input_mode ?? null,
                    'requested_amount_minor' => $legacy->requested_xaf ?? null,
                ];

                $fundingMetadata = [
                    'legacy_payment_wallet_address_id' => $legacy->payment_wallet_address_id ?? null,
                    'legacy_payment_bitcoin_transaction_id' => $legacy->payment_bitcoin_transaction_id ?? null,
                    'received_amount_sats' => $legacy->received_amount_sats ?? null,
                    'payment_expires_at' => $legacy->payment_expires_at ?? null,
                    'payment_credited_at' => $legacy->payment_credited_at ?? null,
                    'lightning_payment_hash' => $legacy->lightning_payment_hash ?? null,
                    'lightning_amount_msat' => $legacy->lightning_amount_msat ?? null,
                    'lightning_invoice_state' => $legacy->lightning_invoice_state ?? null,
                    'lightning_expires_at' => $legacy->lightning_expires_at ?? null,
                    'lightning_settled_at' => $legacy->lightning_settled_at ?? null,
                ];

                DB::table('payout_transactions')->insertOrIgnore([
                    'legacy_btc_mobile_money_payout_id' => $legacy->id,
                    'user_id' => $legacy->user_id,
                    'wallet_id' => $legacy->wallet_id,
                    'reference' => $legacy->reference,
                    'idempotency_key' => $legacy->idempotency_key,
                    'network' => $legacy->network,
                    'country_code' => $legacy->country_code ?? 'CM',
                    'currency_code' => $currency,
                    'payout_rail' => 'mobile_money',
                    'operator' => $legacy->operator,
                    'recipient_reference' => $legacy->recipient_phone,
                    'recipient_details' => json_encode(['phone' => $legacy->recipient_phone]),
                    'wallet_source' => $legacy->wallet_source ?? 'onchain',
                    'funding_source' => $legacy->funding_source ?? 'internal',
                    'funding_status' => $legacy->funding_status ?? 'not_required',
                    'funding_metadata' => json_encode($fundingMetadata),
                    'amount_sats' => $legacy->amount_sats,
                    'gross_amount_minor' => $legacy->gross_xaf,
                    'recipient_amount_minor' => $legacy->payout_xaf,
                    'provider_fee_minor' => $legacy->provider_fee_xaf ?? 0,
                    'platform_fee_minor' => $legacy->platform_fee_xaf ?? 0,
                    'quote_snapshot' => json_encode($quoteSnapshot),
                    'rate_retrieved_at' => $legacy->rate_retrieved_at,
                    'quote_expires_at' => $legacy->quote_expires_at,
                    'status' => $legacy->status,
                    'challenge_expires_at' => $legacy->challenge_expires_at,
                    'challenge_attempts' => $legacy->challenge_attempts ?? 0,
                    'authorized_totp_time_step' => $legacy->authorized_totp_time_step,
                    'authorized_at' => $legacy->authorized_at,
                    'reserved_at' => $legacy->reserved_at,
                    'reservation_released_at' => $legacy->reservation_released_at,
                    'provider' => $legacy->provider,
                    'provider_reference' => $legacy->provider_reference,
                    'provider_status' => $legacy->provider_status,
                    'provider_submission_claimed_at' => $legacy->submission_started_at,
                    'provider_checked_at' => $legacy->provider_checked_at,
                    'settled_at' => $legacy->settled_at,
                    'ledger_posted_at' => $legacy->ledger_posted_at,
                    'refunded_at' => $legacy->refunded_at ?? null,
                    'failure_reason' => $legacy->failure_reason,
                    'provider_response' => $legacy->provider_response,
                    'metadata' => $legacy->metadata,
                    'created_at' => $legacy->created_at,
                    'updated_at' => $legacy->updated_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Refuse destructive rollback after any generic transaction has been
        // created independently of a legacy payout.
        if (Schema::hasTable('payout_transactions') &&
            DB::table('payout_transactions')->whereNull('legacy_btc_mobile_money_payout_id')->exists()) {
            throw new RuntimeException('Cannot roll back payout_transactions after provider-neutral transactions have been created.');
        }

        Schema::dropIfExists('payout_transactions');

        Schema::table('btc_mobile_money_payouts', function (Blueprint $table): void {
            $table->string('funding_status', 30)->default('not_required')->change();
        });
    }
};
