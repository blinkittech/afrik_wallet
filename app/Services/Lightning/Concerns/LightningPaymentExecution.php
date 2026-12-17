<?php

namespace App\Services\Lightning\Concerns;

use App\Middleware\Contracts\Nodes\LightningNode;
use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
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

trait LightningPaymentExecution
{


public function cancelOutgoingPayment(User $user, int $paymentId, Request $request): LightningPayment
{
    return DB::transaction(function () use ($user, $paymentId, $request): LightningPayment {
        // Keep the same user -> payment lock order as authorization and expiry.
        $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        $record = LightningPayment::query()
            ->where('user_id', $lockedUser->getKey())
            ->whereKey($paymentId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($record->direction !== LightningPayment::DIRECTION_OUTGOING) {
            throw ValidationException::withMessages(['payment' => 'Only outgoing Lightning payments can be cancelled here.']);
        }

        if ($record->status === LightningPayment::STATUS_CANCELLED) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('lightning_send', $record->reference, 'Outgoing Lightning payment cancelled before authorization.');
            return $record->fresh();
        }

        if (! in_array($record->status, [LightningPayment::STATUS_PENDING_2FA, LightningPayment::STATUS_COMPLIANCE_REVIEW], true)
            || $record->reserved_at !== null
            || $record->authorized_at !== null) {
            throw ValidationException::withMessages([
                'payment' => 'A Lightning payment can only be cancelled before authorization and execution have started.',
            ]);
        }

        $record->forceFill([
            'status' => LightningPayment::STATUS_CANCELLED,
            'failure_reason' => 'The outgoing Lightning payment was cancelled before authorization.',
        ])->save();
        \App\Models\PayoutRiskAssessment::query()->where('lightning_payment_id', $record->getKey())
            ->where('status', \App\Models\PayoutRiskAssessment::STATUS_PENDING)
            ->update(['status' => \App\Models\PayoutRiskAssessment::STATUS_CANCELLED, 'decision' => 'cancelled', 'review_reason' => 'Customer cancelled before authorization.', 'updated_at' => now()]);

        // This is a database-backed allowance reservation. Releasing it inside
        // the same transaction makes cancellation and allowance release atomic.
        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
            ->release('lightning_send', $record->reference, 'Outgoing Lightning payment cancelled before authorization.');

        $this->activityLogger->log(
            'lightning.wallet.payment_cancelled',
            $lockedUser,
            'An outgoing Lightning payment was cancelled before authorization and execution.',
            [
                'reference' => $record->reference,
                'payment_hash' => $record->payment_hash,
                'network' => $record->network,
            ],
            $request
        );

        return $record->fresh();
    }, 3);
}

public function authorizeAndSend(User $user, int $paymentId, string $code, Request $request): LightningPayment
{
    $this->assertNetworkReady();
    $payment = DB::transaction(function () use ($user, $paymentId, $code, $request) {
        $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        $record = LightningPayment::query()->where('user_id', $lockedUser->getKey())
            ->whereKey($paymentId)->lockForUpdate()->firstOrFail();

        if ($record->direction === LightningPayment::DIRECTION_OUTGOING) {
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->reserve($lockedUser, 'lightning_send', $record->reference, (int) $record->amount_sats + (int) $record->fee_limit_sats, 'SAT');
        }

        if ($record->direction !== 'outgoing'
            || $record->network !== (string) config('bitcoin.lightning.network')
            || $record->status !== LightningPayment::STATUS_PENDING_2FA
            || ! $record->challenge_expires_at || $record->challenge_expires_at->isPast()
            || $record->expires_at?->isPast()) {
            throw ValidationException::withMessages(['code' => 'This Lightning payment is no longer awaiting authorization.']);
        }
        if (! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
            throw ValidationException::withMessages(['code' => 'Enable Google Authenticator before sending Lightning payments.']);
        }

        $timeStep = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, trim($code));
        if ($timeStep === null || ($lockedUser->two_factor_last_used_at_step !== null
            && $timeStep <= (int) $lockedUser->two_factor_last_used_at_step)) {
            throw ValidationException::withMessages(['code' => 'The authenticator code is invalid or has already been used.']);
        }

        $account = LedgerAccount::query()->where('user_id', $lockedUser->getKey())
            ->where('wallet_id', $record->wallet_id)->where('network', $record->network)
            ->where('asset', 'BTC')->where('account_type', 'liability')->where('status', 'active')
            ->lockForUpdate()->first();
        if (! $account) {
            throw ValidationException::withMessages(['code' => 'Your BTC ledger account is not ready for Lightning payments.']);
        }

        $posted = $this->userBalance->getPostedBalanceForAccount($account);
        $reserved = (int) BitcoinPayout::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->reservingBalance()->sum('total_debit_sats');
        $reserved += (int) BtcMobileMoneyPayout::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->reservingBalance()->sum('amount_sats');
        $reserved += (int) LightningPayment::query()->where('user_id', $lockedUser->getKey())->where('network', $record->network)->whereKeyNot($record->id)->reservingBalance()->sum('total_debit_sats');
        $required = (int) $record->amount_sats + (int) $record->fee_limit_sats;
        if ($required > max(0, $posted - $reserved)) {
            throw ValidationException::withMessages(['code' => 'Insufficient available BTC balance for this Lightning payment and its fee limit.']);
        }

        $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
        $record->forceFill([
            'status' => LightningPayment::STATUS_IN_FLIGHT,
            'authorized_at' => now(),
            'authorized_totp_time_step' => $timeStep,
            'reserved_at' => now(),
            'reservation_released_at' => null,
            'total_debit_sats' => $required,
        ])->save();

        $this->activityLogger->log('lightning.wallet.payment_authorized', $lockedUser,
            'A Lightning payment was authorized and its maximum debit reserved.', [
                'reference' => $record->reference,
                'amount_sats' => $record->amount_sats,
                'fee_limit_sats' => $record->fee_limit_sats,
                'reserved_sats' => $required,
                'network' => $record->network,
            ], $request);

        return $record->fresh();
    }, 3);

    try {
        $result = $this->lnd->sendPayment(
            $payment->payment_request,
            (int) $payment->fee_limit_sats,
            (int) config('bitcoin.lightning.payment_timeout_seconds', 60)
        );
        return $this->applyOutgoingUpdate($payment, $result, $user);
    } catch (Throwable $exception) {
        // The request may have reached LND. Never downgrade a confirmed success
        // or a posted ledger journal because another reconciler may have won the race.
        $latest = DB::transaction(function () use ($payment) {
            $record = LightningPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($record->status === LightningPayment::STATUS_IN_FLIGHT && ! $record->ledger_posted_at) {
                $record->forceFill([
                    'status' => LightningPayment::STATUS_UNKNOWN,
                    'failure_reason' => 'Payment result is being reconciled with the Lightning node.',
                ])->save();
            }
            return $record->fresh();
        }, 3);

        if ($latest->ledger_posted_at || in_array($latest->status, [LightningPayment::STATUS_FAILED, LightningPayment::STATUS_EXPIRED], true)) {
            report($exception);
            return $latest;
        }

        $event = $latest->status === LightningPayment::STATUS_SUCCEEDED
            ? 'lightning.wallet.ledger_posting_pending'
            : 'lightning.wallet.payment_result_unknown';
        $description = $latest->status === LightningPayment::STATUS_SUCCEEDED
            ? 'LND confirmed the payment, but its ledger posting remains pending reconciliation.'
            : 'The Lightning payment result is uncertain and remains reserved for reconciliation.';
        $this->activityLogger->log($event, $user, $description, [
            'reference' => $latest->reference,
            'payment_hash' => $latest->payment_hash,
            'exception_class' => get_class($exception),
        ], $request);
        report($exception);
        return $latest;
    }
}

/**
 * Refresh one user's incoming invoice against LND.
 * Settlement is always verified and posted through the existing ledger service.
 */
}
