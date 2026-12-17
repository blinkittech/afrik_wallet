<?php

namespace App\Services\Lightning\Concerns;

use App\Middleware\Contracts\Nodes\LightningNode;
use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Services\Ledger\LedgerService;
use App\Services\Security\TwoFactorService;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

trait LightningPaymentReconciliation
{

public function refreshOutgoingPayment(User $user, int $paymentId): LightningPayment
{
    $this->assertNetworkReady();
    $payment = LightningPayment::query()
        ->where('user_id', $user->getKey())
        ->where('network', (string) config('bitcoin.lightning.network'))
        ->where('direction', LightningPayment::DIRECTION_OUTGOING)
        ->whereKey($paymentId)
        ->firstOrFail();

    if (! in_array($payment->status, [
        LightningPayment::STATUS_IN_FLIGHT,
        LightningPayment::STATUS_UNKNOWN,
        LightningPayment::STATUS_SUCCEEDED,
    ], true)) {
        return $payment;
    }

    $result = $this->lnd->trackPayment($payment->payment_hash);
    return $this->applyOutgoingUpdate($payment, $result, $user);
}


public function reconcile(int $limit = 50): int
{
    if (! config('bitcoin.lightning.enabled')) {
        return 0;
    }
    $this->assertNetworkReady();
    $network = (string) config('bitcoin.lightning.network');
    $staleInvoiceClaims = LightningPayment::query()
        ->where('network', $network)
        ->where('direction', LightningPayment::DIRECTION_INCOMING)
        ->where('status', LightningPayment::STATUS_CREATING)
        ->where('payment_request', 'like', 'pending://%')
        ->where('created_at', '<=', now()->subMinutes(5))
        ->update([
            'status' => LightningPayment::STATUS_UNKNOWN,
            'failure_reason' => 'Invoice creation was interrupted before the LND result was recorded. Do not retry with a new idempotency key.',
            'updated_at' => now(),
        ]);

    // Expiration must use the same user -> payment lock order as TOTP
    // authorization. A bulk UPDATE here could otherwise wait for an
    // authorization transaction and then overwrite its newly in-flight
    // state with EXPIRED after the external LND send has started.
    $processed = $staleInvoiceClaims + $this->expirePendingOutgoingAuthorizations($network, $limit);
    $processed += $this->reconcileIncomingInvoiceClaims($network, $limit);

    $incoming = LightningPayment::query()->where('network', $network)
        ->where('direction', LightningPayment::DIRECTION_INCOMING)
        ->whereIn('status', [
            LightningPayment::STATUS_PENDING,
            LightningPayment::STATUS_SUCCEEDED,
            LightningPayment::STATUS_EXPIRED,
            LightningPayment::STATUS_CANCELLED,
        ])
        ->where('payment_request', 'not like', 'pending://%')
        ->whereNull('ledger_posted_at')->orderBy('id')->limit(max(1, min($limit, 250)))->get();

    foreach ($incoming as $payment) {
        try {
            $invoice = $this->lnd->lookupInvoice($payment->payment_hash);
            $beforeStatus = $payment->status;
            $beforePostedAt = $payment->ledger_posted_at;
            $updated = $this->applyIncomingInvoiceUpdate($payment, $invoice);

            if ($updated->status !== $beforeStatus || $updated->ledger_posted_at !== $beforePostedAt) {
                $processed++;
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    $outgoing = LightningPayment::query()->where('network', $network)
        ->where('direction', 'outgoing')
        ->whereIn('status', [LightningPayment::STATUS_IN_FLIGHT, LightningPayment::STATUS_UNKNOWN, LightningPayment::STATUS_SUCCEEDED])
        ->whereNull('ledger_posted_at')->orderBy('id')->limit(max(1, min($limit, 250)))->get();
    foreach ($outgoing as $payment) {
        try {
            $result = $this->lnd->trackPayment($payment->payment_hash);
            $this->applyOutgoingUpdate($payment, $result, $payment->user);
            $processed++;
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    // Repair the small crash window between a terminal payment transition and
    // consuming/releasing its separate compliance allowance reservation.
    $processed += $this->reconcileTerminalOutgoingLimitReservations($network, $limit);

    return $processed;
}

/**
 * Expire unapproved outgoing payments without racing TOTP authorization.
 * The lock order intentionally matches authorizeAndSend(): user first,
 * then the user's Lightning payment.
 */

private function expirePendingOutgoingAuthorizations(string $network, int $limit): int
{
    $candidates = LightningPayment::query()
        ->where('network', $network)
        ->where('direction', LightningPayment::DIRECTION_OUTGOING)
        ->whereIn('status', [LightningPayment::STATUS_PENDING_2FA, LightningPayment::STATUS_COMPLIANCE_REVIEW])
        ->where(function ($query) {
            $query->whereNull('challenge_expires_at')
                ->orWhere('challenge_expires_at', '<=', now())
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '<=', now());
        })
        ->orderBy('id')
        ->limit(max(1, min($limit, 250)))
        ->get(['id', 'user_id']);

    $expired = 0;

    foreach ($candidates as $candidate) {
        $didExpire = DB::transaction(function () use ($candidate, $network): bool {
            $lockedUser = User::query()
                ->whereKey($candidate->user_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedUser) {
                return false;
            }

            $record = LightningPayment::query()
                ->where('user_id', $lockedUser->getKey())
                ->whereKey($candidate->getKey())
                ->lockForUpdate()
                ->first();

            if (! $record
                || $record->network !== $network
                || $record->direction !== LightningPayment::DIRECTION_OUTGOING
                || ! in_array($record->status, [LightningPayment::STATUS_PENDING_2FA, LightningPayment::STATUS_COMPLIANCE_REVIEW], true)
                || (($record->challenge_expires_at?->isFuture() ?? false)
                    && ($record->expires_at?->isFuture() ?? false))) {
                return false;
            }

            $record->forceFill([
                'status' => LightningPayment::STATUS_EXPIRED,
                'failure_reason' => 'The authorization challenge or Lightning invoice expired before authorization.',
            ])->save();
            \App\Models\PayoutRiskAssessment::query()->where('lightning_payment_id', $record->getKey())
                ->where('status', \App\Models\PayoutRiskAssessment::STATUS_PENDING)
                ->update(['status' => \App\Models\PayoutRiskAssessment::STATUS_EXPIRED, 'decision' => 'expired', 'review_reason' => 'Authorization or invoice expired before compliance review was completed.', 'updated_at' => now()]);

            return true;
        }, 3);

        if ($didExpire) {
            $expiredRecord = LightningPayment::query()->find($candidate->getKey());
            if ($expiredRecord) {
                try {
                    app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                        ->release('lightning_send', $expiredRecord->reference, 'Authorization or invoice expired before the Lightning payment was sent.');
                } catch (Throwable $exception) {
                    // The terminal payment state is durable. A later reconciliation
                    // pass repairs the still-reserved allowance without sending BTC.
                    report($exception);
                }
            }
            $expired++;
        }
    }

    return $expired;
}


private function reconcileTerminalOutgoingLimitReservations(string $network, int $limit): int
{
    $payments = LightningPayment::query()
        ->where('network', $network)
        ->where('direction', LightningPayment::DIRECTION_OUTGOING)
        ->where(function ($query) {
            $query->whereIn('status', [LightningPayment::STATUS_FAILED, LightningPayment::STATUS_EXPIRED])
                ->orWhere(function ($success) {
                    $success->where('status', LightningPayment::STATUS_SUCCEEDED)
                        ->whereNotNull('ledger_posted_at');
                });
        })
        ->whereExists(function ($query) {
            $query->selectRaw('1')
                ->from('transaction_limit_reservations')
                ->whereColumn('transaction_limit_reservations.transaction_reference', 'lightning_payments.reference')
                ->where('transaction_limit_reservations.transaction_type', 'lightning_send')
                ->where('transaction_limit_reservations.status', TransactionLimitReservation::RESERVED);
        })
        ->orderBy('id')
        ->limit(max(1, min($limit, 250)))
        ->get();

    $repaired = 0;
    foreach ($payments as $payment) {
        try {
            if ($payment->status === LightningPayment::STATUS_SUCCEEDED) {
                app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                    ->consume('lightning_send', $payment->reference);
            } else {
                app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                    ->release('lightning_send', $payment->reference, 'LND confirmed that the outgoing Lightning payment did not settle.');
            }
            $repaired++;
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    return $repaired;
}

private function isValidLightningPaymentResultInteger(mixed $value): bool
{
    if (is_int($value)) {
        return $value >= 0;
    }
    if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]*)$/', $value)) {
        return false;
    }

    $maximum = (string) PHP_INT_MAX;
    return strlen($value) < strlen($maximum)
        || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) <= 0);
}

private function applyOutgoingUpdate(LightningPayment $payment, array $result, ?User $user): LightningPayment
{
    $state = strtoupper((string) ($result['status'] ?? ''));
    $lockedPayment = DB::transaction(function () use ($payment, $result, $state) {
        $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

        // Terminal states must never be overwritten by a stale in-flight update.
        if (in_array($record->status, [LightningPayment::STATUS_FAILED, LightningPayment::STATUS_EXPIRED], true)) {
            return $record;
        }

        $reportedHash = strtolower((string) ($result['payment_hash'] ?? ''));
        if ($reportedHash === '' || $reportedHash !== strtolower($record->payment_hash)) {
            if ($record->status !== LightningPayment::STATUS_SUCCEEDED) {
                $record->forceFill([
                    'status' => LightningPayment::STATUS_UNKNOWN,
                    'failure_reason' => 'LND returned a payment hash that does not match the authorized invoice.',
                ])->save();
            }
            return $record->fresh();
        }

        if ($record->status === LightningPayment::STATUS_SUCCEEDED) {
            return $record;
        }

        if ($state === 'SUCCEEDED') {
            if (! array_key_exists('value_sat', $result) || ! array_key_exists('fee_sat', $result)
                || ! $this->isValidLightningPaymentResultInteger($result['value_sat'])
                || ! $this->isValidLightningPaymentResultInteger($result['fee_sat'])) {
                $record->forceFill([
                    'status' => LightningPayment::STATUS_UNKNOWN,
                    'failure_reason' => 'LND omitted or returned malformed settled amount or actual fee values. Manual reconciliation is required.',
                ])->save();
                return $record->fresh();
            }

            $paidSats = (int) $result['value_sat'];
            $feeSats = (int) $result['fee_sat'];
            if ($paidSats !== (int) $record->amount_sats || $feeSats < 0
                || $feeSats > (int) $record->fee_limit_sats
                || $paidSats > PHP_INT_MAX - $feeSats) {
                $record->forceFill([
                    'status' => LightningPayment::STATUS_UNKNOWN,
                    'failure_reason' => 'LND reported a successful payment with values outside the authorized limits. Manual reconciliation is required.',
                ])->save();
                return $record->fresh();
            }

            $record->forceFill([
                'status' => LightningPayment::STATUS_SUCCEEDED,
                'fee_sats' => $feeSats,
                'total_debit_sats' => $paidSats + $feeSats,
                'settled_at' => now(),
                'failure_reason' => null,
            ])->save();
            return $record->fresh();
        }

        if ($state === 'FAILED') {
            $record->forceFill([
                'status' => LightningPayment::STATUS_FAILED,
                'reservation_released_at' => now(),
                'failure_reason' => 'LND reported that the Lightning payment failed.',
            ])->save();
            $failed = $record->fresh();
            $this->developerWebhooks?->dispatchLightningPaymentFailed($failed);
            return $failed;
        }

        if ($state === 'IN_FLIGHT' || $state === '') {
            $record->forceFill(['status' => LightningPayment::STATUS_IN_FLIGHT])->save();
        }

        return $record->fresh();
    }, 3);

    // A process may have stopped after LND confirmed success but before the ledger
    // journal was posted. Successful records remain reserved until this succeeds.
    if ($lockedPayment->status === LightningPayment::STATUS_SUCCEEDED && ! $lockedPayment->ledger_posted_at) {
        // If posting fails, keep status=succeeded and ledger_posted_at=null.
        // reservingBalance() retains the reservation, and the reconciler retries
        // only the ledger step after checking LND again.
        $posted = $this->ledger->debitLightningWalletPayment($lockedPayment);
        if ($posted) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->consume('lightning_send', $lockedPayment->reference);
            $this->activityLogger->log('lightning.wallet.payment_settled', $user,
                'An outgoing Lightning payment settled and was posted to the BTC ledger.', [
                    'reference' => $lockedPayment->reference,
                    'payment_hash' => $lockedPayment->payment_hash,
                    'amount_sats' => $lockedPayment->amount_sats,
                    'fee_sats' => $lockedPayment->fee_sats,
                    'network' => $lockedPayment->network,
                ]);
        }
    } elseif ($lockedPayment->status === LightningPayment::STATUS_FAILED) {
        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
            ->release('lightning_send', $lockedPayment->reference, 'LND confirmed the outgoing payment failed.');
        $this->activityLogger->log('lightning.wallet.payment_failed', $user,
            'An outgoing Lightning payment failed and its reservation was released.', [
                'reference' => $lockedPayment->reference,
                'payment_hash' => $lockedPayment->payment_hash,
                'network' => $lockedPayment->network,
            ]);
    }

    return $lockedPayment->fresh();
}
}
