<?php

namespace App\Observers;

use App\Middleware\Notifications\NotificationEventRecorder;
use App\Models\LightningPayment;

final class LightningNotificationObserver
{
    public function __construct(
        private readonly NotificationEventRecorder $recorder,
    ) {
    }

    public function updated(LightningPayment $payment): void
    {
        if (! $payment->wasChanged('status') && ! $payment->wasChanged('ledger_posted_at')) {
            return;
        }

        if (! in_array($payment->status, [
            LightningPayment::STATUS_SUCCEEDED,
            LightningPayment::STATUS_FAILED,
        ], true)) {
            return;
        }

        // Successful Lightning events are emitted only after the corresponding
        // BTC ledger journal has been posted, not merely when LND reports settle.
        if ($payment->status === LightningPayment::STATUS_SUCCEEDED && ! $payment->ledger_posted_at) {
            return;
        }

        $eventType = match (true) {
            $payment->direction === LightningPayment::DIRECTION_INCOMING
                && $payment->status === LightningPayment::STATUS_SUCCEEDED => 'lightning.payment.received',
            $payment->direction === LightningPayment::DIRECTION_OUTGOING
                && $payment->status === LightningPayment::STATUS_SUCCEEDED => 'lightning.payment.sent',
            $payment->direction === LightningPayment::DIRECTION_OUTGOING
                && $payment->status === LightningPayment::STATUS_FAILED => 'lightning.payment.failed',
            default => null,
        };

        if ($eventType === null) {
            return;
        }

        $payment->loadMissing('user');

        $this->recorder->record(
            $eventType,
            $eventType . ':' . $payment->getKey(),
            $payment->user_id,
            $payment,
            [
                'network' => (string) $payment->network,
                'reference' => (string) $payment->reference,
                'payment_hash' => (string) $payment->payment_hash,
                'direction' => (string) $payment->direction,
                'amount_sats' => (int) $payment->amount_sats,
                'fee_sats' => (int) ($payment->fee_sats ?? 0),
                'total_debit_sats' => (int) ($payment->total_debit_sats ?? 0),
                'status' => (string) $payment->status,
                'settled_at' => $payment->settled_at?->toIso8601String(),
                'failure_reason' => $payment->status === LightningPayment::STATUS_FAILED
                    ? (string) ($payment->failure_reason ?? '')
                    : null,
            ],
        );
    }
}
