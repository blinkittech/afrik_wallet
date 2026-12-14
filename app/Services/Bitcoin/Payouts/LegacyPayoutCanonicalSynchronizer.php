<?php

namespace App\Services\Bitcoin\Payouts;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Keeps the provider-neutral payout lifecycle projection aligned with the
 * legacy Cameroon workflow while the execution cutover is in progress.
 *
 * This service never creates a missing canonical transaction. A missing link
 * is a data-integrity condition and dispatch remains fail-closed.
 */
class LegacyPayoutCanonicalSynchronizer
{
    public function sync(BtcMobileMoneyPayout $legacy): ?PayoutTransaction
    {
        return DB::transaction(function () use ($legacy): ?PayoutTransaction {
            $canonical = PayoutTransaction::query()
                ->where('legacy_btc_mobile_money_payout_id', $legacy->getKey())
                ->lockForUpdate()
                ->first();

            if (! $canonical) {
                return null;
            }

            $provider = $legacy->provider ? strtolower(trim((string) $legacy->provider)) : null;
            if ($canonical->provider !== null && $provider !== null
                && ! hash_equals(strtolower((string) $canonical->provider), $provider)) {
                throw new RuntimeException('Legacy payout provider conflicts with its immutable canonical provider assignment.');
            }

            $fundingMetadata = array_merge((array) $canonical->funding_metadata, array_filter([
                'payment_wallet_address_id' => $legacy->payment_wallet_address_id,
                'payment_bitcoin_transaction_id' => $legacy->payment_bitcoin_transaction_id,
                'received_amount_sats' => $legacy->received_amount_sats,
                'payment_expires_at' => $legacy->payment_expires_at?->toIso8601String(),
                'payment_credited_at' => $legacy->payment_credited_at?->toIso8601String(),
                'funding_failure_reason' => $legacy->funding_failure_reason,
                'lightning_payment_hash' => $legacy->lightning_payment_hash,
                'lightning_payment_request' => $legacy->lightning_payment_request,
                'lightning_amount_msat' => $legacy->lightning_amount_msat,
                'lightning_invoice_state' => $legacy->lightning_invoice_state,
                'lightning_expires_at' => $legacy->lightning_expires_at?->toIso8601String(),
                'lightning_settled_at' => $legacy->lightning_settled_at?->toIso8601String(),
                'lightning_failure_reason' => $legacy->lightning_failure_reason,
            ], static fn ($value) => $value !== null));

            $canonical->forceFill([
                'funding_status' => (string) ($legacy->funding_status ?: 'not_required'),
                'funding_metadata' => $fundingMetadata,
                'status' => (string) $legacy->status,
                'challenge_expires_at' => $legacy->challenge_expires_at,
                'challenge_attempts' => (int) $legacy->challenge_attempts,
                'authorized_totp_time_step' => $legacy->authorized_totp_time_step,
                'authorized_at' => $legacy->authorized_at,
                'reserved_at' => $legacy->reserved_at,
                'reservation_released_at' => $legacy->reservation_released_at,
                'provider' => $canonical->provider ?? $provider,
                'provider_reference' => $legacy->provider_reference,
                'provider_status' => $legacy->provider_status,
                'provider_submission_claimed_at' => $legacy->submission_started_at,
                'provider_checked_at' => $legacy->provider_checked_at,
                'settled_at' => $legacy->settled_at,
                'ledger_posted_at' => $legacy->ledger_posted_at,
                'refunded_at' => $legacy->refunded_at,
                'failure_reason' => $legacy->failure_reason,
                'provider_response' => $legacy->provider_response,
                'metadata' => array_merge((array) $canonical->metadata, (array) $legacy->metadata),
            ])->save();

            return $canonical->fresh();
        }, 3);
    }

    /** Synchronize records after a legacy bulk update, which bypasses Eloquent events. */
    public function syncManyByLegacyIds(iterable $ids): int
    {
        $count = 0;
        foreach ($ids as $id) {
            $legacy = BtcMobileMoneyPayout::query()->find($id);
            if ($legacy && $this->sync($legacy)) {
                $count++;
            }
        }
        return $count;
    }
}
