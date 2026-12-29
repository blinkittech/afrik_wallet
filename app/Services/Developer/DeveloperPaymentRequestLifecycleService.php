<?php

namespace App\Services\Developer;

use App\Models\BitcoinTransaction;
use App\Models\DeveloperPaymentRequest;
use Illuminate\Support\Facades\DB;

class DeveloperPaymentRequestLifecycleService
{
    public function __construct(
        private readonly DeveloperWebhookEventDispatcher $webhookDispatcher
    ) {}

    public function syncForDeposit(BitcoinTransaction $deposit): void
    {
        if (! $deposit->wallet_address_id) {
            return;
        }

        // Middleware-owned collection sessions share AFRIK's existing deposit
        // confirmation and ledger-credit lifecycle. Core wallet processing is
        // unchanged; this is an additional post-credit lifecycle observer.
        app(\App\Middleware\Payments\Collections\BitcoinCollectionLifecycleService::class)
            ->syncForDeposit($deposit);

        $paymentRequestId = DeveloperPaymentRequest::query()
            ->where('wallet_address_id', $deposit->wallet_address_id)
            ->value('id');

        if ($paymentRequestId) {
            $this->syncForPaymentRequest((int) $paymentRequestId);
        }
    }

    public function syncForPaymentRequest(int $paymentRequestId): void
    {
        DB::transaction(function () use ($paymentRequestId): void {
            $paymentRequest = DeveloperPaymentRequest::query()
                ->whereKey($paymentRequestId)
                ->lockForUpdate()
                ->first();

            if (! $paymentRequest) {
                return;
            }

            $deposits = BitcoinTransaction::query()
                ->where('wallet_address_id', $paymentRequest->wallet_address_id)
                ->where('network', $paymentRequest->network);

            $creditedAmount = (int) (clone $deposits)
                ->where('status', 'credited')
                ->whereNotNull('credited_at')
                ->sum('amount_sats');

            $pendingAmount = (int) (clone $deposits)
                ->whereIn('status', [
                    'detected',
                    'confirming',
                    'confirmed',
                ])
                ->whereNull('credited_at')
                ->sum('amount_sats');

            $hasReorganisationReview = (clone $deposits)
                ->where('status', 'reorg_review')
                ->exists();

            $firstDetectedAt = (clone $deposits)
                ->whereNotNull('detected_at')
                ->min('detected_at');

            if (
                $paymentRequest->first_payment_detected_at === null
                && $firstDetectedAt !== null
            ) {
                $paymentRequest->first_payment_detected_at = $firstDetectedAt;
            }

            $now = now();

            $hasExpired = $paymentRequest->expires_at !== null
                && $now->greaterThanOrEqualTo($paymentRequest->expires_at);

            if ($hasExpired && $paymentRequest->expired_at === null) {
                $paymentRequest->expired_at = $paymentRequest->expires_at;
            }

            $expectedAmount = (int) $paymentRequest->amount_sats;

            if ($hasReorganisationReview) {
                $paymentRequest->status =
                    DeveloperPaymentRequest::STATUS_REVIEW_REQUIRED;
            } elseif ($creditedAmount >= $expectedAmount) {
                $paymentRequest->status = $creditedAmount > $expectedAmount
                    ? DeveloperPaymentRequest::STATUS_OVERPAID
                    : DeveloperPaymentRequest::STATUS_COMPLETED;

                $paymentRequest->completed_at ??= $now;
            } elseif ($pendingAmount > 0) {
                // Do not classify an order as underpaid while an incoming
                // Bitcoin payment is still awaiting confirmation or credit.
                $paymentRequest->status =
                    DeveloperPaymentRequest::STATUS_DETECTED;
            } elseif ($creditedAmount > 0) {
                $paymentRequest->status = $hasExpired
                    ? DeveloperPaymentRequest::STATUS_UNDERPAID
                    : DeveloperPaymentRequest::STATUS_PARTIALLY_PAID;
            } elseif ($hasExpired) {
                $paymentRequest->status =
                    DeveloperPaymentRequest::STATUS_EXPIRED;
            } else {
                $paymentRequest->status =
                    DeveloperPaymentRequest::STATUS_PENDING;
            }

            $shouldDispatchPaymentReceived =
                ! $hasReorganisationReview
                && $creditedAmount >= $expectedAmount
                && $paymentRequest->payment_received_at === null;

            if ($shouldDispatchPaymentReceived) {
                $paymentRequest->payment_received_at = $now;
            }

            $paymentRequest->save();

            if ($shouldDispatchPaymentReceived) {
                $this->webhookDispatcher->dispatchPaymentReceived(
                    $paymentRequest->fresh(['walletAddress']),
                    $creditedAmount
                );
            }
        }, 3);
    }
}
