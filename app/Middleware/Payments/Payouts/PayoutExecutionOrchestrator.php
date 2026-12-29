<?php

namespace App\Middleware\Payments\Payouts;

use App\Jobs\DispatchBtcMobileMoneyPayoutJob;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Middleware\Payments\ValueObjects\PayoutExecutionStatus;
use App\Middleware\Contracts\Providers\PayoutProviderException;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Middleware\Contracts\Payments\PayoutSettlementGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The single provider submission boundary for every canonical BTC-to-local-fiat payout route.
 * A payout is claimed in PostgreSQL before the network request. The claim is
 * deliberately at-most-once: an uncertain HTTP result is reconciled, never
 * blindly submitted again.
 */
class PayoutExecutionOrchestrator
{
    public function __construct(
        private readonly PayoutProviderRegistry $providers,
        private readonly PayoutSettlementGateway $settlement,
        private readonly ActivityLogger $activityLogger,
        private readonly PayoutCorridorResolver $corridors,
    ) {}

    public function queue(BtcMobileMoneyPayout $payout): void
    {
        try {
            DispatchBtcMobileMoneyPayoutJob::dispatch((int) $payout->id)->afterCommit();
        } catch (Throwable $exception) {
            // The scheduled recovery command will enqueue any still-unclaimed
            // debit-posted payout. Never undo a committed user debit here.
            report($exception);
            try {
                $this->activityLogger->log(
                    'bitcoin.mobile_money.dispatch_queue_failed',
                    $payout->user,
                    'The Mobile Money payout was debited and accepted, but dispatch could not be queued. Recovery will retry queueing without repeating the debit.',
                    ['transfer_reference' => $payout->reference]
                );
            } catch (Throwable $loggingException) {
                report($loggingException);
            }
        }
    }

    /** Queue execution by canonical payout transaction ID. */
    public function queueCanonical(PayoutTransaction $transaction): void
    {
        try {
            DispatchBtcMobileMoneyPayoutJob::dispatch((int) $transaction->id, true)->afterCommit();
        } catch (Throwable $exception) {
            report($exception);
            try {
                $this->activityLogger->log(
                    'bitcoin.payout.dispatch_queue_failed',
                    $transaction->user,
                    'The canonical payout debit is posted, but dispatch could not be queued. Recovery will retry queueing without repeating the debit.',
                    ['transfer_reference' => $transaction->reference]
                );
            } catch (Throwable $loggingException) {
                report($loggingException);
            }
        }
    }

    /**
     * Provider submission path for canonical payouts. No legacy payout row is
     * loaded, required, locked or updated by this method.
     */
    public function dispatchCanonical(int $transactionId): bool
    {
        $candidate = PayoutTransaction::query()->find($transactionId);
        if (! $candidate) {
            return false;
        }

        $provider = $this->corridors->resolve($candidate);
        $providerId = strtolower(trim($provider->identifier()));

        $transaction = DB::transaction(function () use ($candidate, $providerId): ?PayoutTransaction {
            $locked = PayoutTransaction::query()->whereKey($candidate->id)->lockForUpdate()->first();
            if (! $locked
                || $locked->status !== PayoutTransaction::STATUS_PROCESSING
                || $locked->ledger_posted_at === null
                || $locked->reserved_at === null
                || $locked->reservation_released_at !== null
                || $locked->provider_submission_claimed_at !== null
                || $locked->provider_reference !== null
                || $locked->provider_checked_at !== null
                || $locked->authorized_at === null
                || (int) $locked->amount_sats <= 0
                || (int) $locked->gross_amount_minor <= 0
                || (int) $locked->recipient_amount_minor <= 0
                || trim((string) $locked->recipient_reference) === '') {
                return null;
            }

            if ($locked->provider !== null
                && ! hash_equals(strtolower((string) $locked->provider), $providerId)) {
                throw new RuntimeException('The canonical payout is already assigned to a different provider.');
            }

            // The double-entry BTC debit is the funding authority. A timestamp
            // alone is insufficient, so verify the journal before claiming.
            $this->settlement->assertDebitPosted($locked);

            $locked->forceFill([
                'provider' => $providerId,
                'provider_submission_claimed_at' => now(),
                'provider_status' => 'SUBMITTING',
            ])->save();

            return $locked->fresh();
        }, 3);

        if (! $transaction) {
            return false;
        }

        try {
            $recipientDetails = (array) $transaction->recipient_details;
            $recipient = $transaction->recipient_reference ?: (string) ($recipientDetails['phone'] ?? '');
            if (! is_string($recipient) || trim($recipient) === '') {
                throw new RuntimeException('The canonical payout recipient is missing.');
            }

            $result = $provider->submit([
                'amount' => $this->providerSubmissionAmount($transaction, $providerId),
                'currency' => strtoupper((string) $transaction->currency_code),
                'country_code' => strtoupper((string) $transaction->country_code),
                'payout_rail' => strtolower((string) $transaction->payout_rail),
                'recipient' => $recipient,
                'recipient_reference' => $transaction->recipient_reference,
                'recipient_details' => (array) $transaction->recipient_details,
                'operator' => $transaction->operator,
                'description' => 'AFRIK payout ' . $transaction->reference,
                'external_reference' => $transaction->reference,
            ]);
            $status = strtoupper(trim((string) ($result['status'] ?? '')));
            if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
                throw new RuntimeException('Payment provider returned an unsupported payout status.');
            }

            $providerReference = $result['reference'] ?? null;
            DB::transaction(function () use ($transaction, $result, $status, $providerReference): void {
                $locked = PayoutTransaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
                if ($providerReference !== null && (! is_string($providerReference) || trim($providerReference) === '')) {
                    throw new RuntimeException('Payment provider returned an invalid provider reference.');
                }
                if ($providerReference !== null && $locked->provider_reference !== null
                    && ! hash_equals((string) $locked->provider_reference, (string) $providerReference)) {
                    throw new RuntimeException('Provider reference conflicts with the canonical payout record.');
                }
                if (! in_array($locked->status, [PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED], true)) {
                    $locked->forceFill([
                        'provider_reference' => $providerReference ?: $locked->provider_reference,
                        'provider_status' => $status,
                        'provider_environment' => isset($result['environment']) ? (string) $result['environment'] : $locked->provider_environment,
                        'provider_checked_at' => now(),
                        'provider_response' => $this->safeResponse($result),
                    ])->save();
                }
            }, 3);

            $fresh = $transaction->fresh();
            if (in_array($status, ['SUCCESSFUL', 'FAILED'], true)
                && ! in_array($fresh->status, [PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED], true)) {
                $outcome = app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($fresh, $result);
                if ($status === 'SUCCESSFUL') {
                    $this->settlement->settle($fresh, $outcome);
                } else {
                    $this->settlement->fail($fresh, $outcome);
                }
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);
            if ($exception instanceof PayoutProviderException && $exception->definitiveNoAcceptance) {
                $fresh = DB::transaction(function () use ($transaction, $exception): ?PayoutTransaction {
                    $locked = PayoutTransaction::query()->whereKey($transaction->id)->lockForUpdate()->first();
                    if (! $locked || ! in_array($locked->status, [PayoutTransaction::STATUS_PROCESSING, PayoutTransaction::STATUS_PROVIDER_UNKNOWN], true)
                        || $locked->reservation_released_at !== null) {
                        return null;
                    }
                    $locked->forceFill([
                        'provider_status' => 'FAILED',
                        'provider_checked_at' => now(),
                        'provider_response' => ['normalized_error' => $exception->error->value, 'definitive_no_acceptance' => true],
                        'failure_reason' => 'Provider confirmed non-acceptance (' . $exception->error->value . '). The BTC debit will be refunded through the canonical ledger.',
                    ])->save();
                    return $locked->fresh();
                }, 3);
                if ($fresh) {
                    $recipient = (string) ($fresh->recipient_reference ?? '');
                    $outcome = new PayoutExecutionOutcome(
                        (string) $fresh->reference,
                        PayoutExecutionStatus::FAILED,
                        strtoupper((string) $fresh->currency_code),
                        null,
                        $recipient !== '' ? $recipient : null,
                        $fresh->operator !== null ? (string) $fresh->operator : null,
                    );
                    $this->settlement->fail($fresh, $outcome);
                }
                return false;
            }

            PayoutTransaction::query()->whereKey($transaction->id)
                ->whereIn('status', [PayoutTransaction::STATUS_PROCESSING, PayoutTransaction::STATUS_PROVIDER_UNKNOWN])
                ->update([
                    'failure_reason' => 'Provider submission outcome is uncertain. The BTC debit remains posted and reserved. AFRIK will not submit this payout again.',
                    'provider_response' => ['normalized_error' => $exception instanceof PayoutProviderException ? $exception->error->value : 'unknown'],
                ]);
            try {
                $this->activityLogger->log(
                    'bitcoin.payout.submission_response_uncertain',
                    $transaction->user,
                    'Provider submission outcome is uncertain. The canonical BTC debit remains posted and reserved, and duplicate submission is blocked.',
                    ['transfer_reference' => $transaction->reference, 'normalized_error' => $exception instanceof PayoutProviderException ? $exception->error->value : 'unknown']
                );
            } catch (Throwable $loggingException) {
                report($loggingException);
            }
            return false;
        }
    }

    public function assertReady(?BtcMobileMoneyPayout $payout = null): void
    {
        if (! (bool) config('services.fiat_payouts.enabled', false)) {
            throw new RuntimeException('The global fiat payout deployment switch is disabled.');
        }

        if ($payout !== null) {
            $transaction = PayoutTransaction::query()
                ->where('legacy_btc_mobile_money_payout_id', $payout->id)
                ->first();

            if (! $transaction) {
                throw new RuntimeException('The canonical payout transaction is missing for this legacy payout.');
            }

            $this->corridors->resolve($transaction);
            return;
        }

        // Readiness without a payout cannot select a corridor. The default provider
        // is a tie-breaker only after an actual country/currency/rail is known.
        // Keep this check limited to the global deployment kill switch.
        if ($this->providers->capabilities() === []) {
            throw new RuntimeException('No payout adapters are registered.');
        }
    }

    public function dispatch(int $payoutId): bool
    {
        $candidate = BtcMobileMoneyPayout::query()->find($payoutId);
        if (! $candidate) {
            return false;
        }

        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $candidate->id)
            ->first();
        if (! $canonical) {
            throw new RuntimeException('The canonical payout transaction is missing for this legacy payout.');
        }

        $this->assertReady($candidate);
        $provider = $this->corridors->resolve($canonical);
        $providerId = strtolower(trim($provider->identifier()));

        // The canonical record is locked first and owns the one-time claim.
        // The legacy row is updated in the same transaction as a compatibility
        // projection for legacy customer history and adjacent funding workflows.
        [$transaction, $payout] = DB::transaction(function () use ($payoutId, $canonical, $provider, $providerId): array {
            $transaction = PayoutTransaction::query()->whereKey($canonical->id)->lockForUpdate()->first();
            $payout = BtcMobileMoneyPayout::query()->whereKey($payoutId)->lockForUpdate()->first();
            if (! $transaction || ! $payout
                || (int) $transaction->legacy_btc_mobile_money_payout_id !== (int) $payout->id
                || $transaction->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                || $transaction->ledger_posted_at === null
                || $transaction->reservation_released_at !== null
                || $transaction->provider_submission_claimed_at !== null
                || $transaction->provider_reference !== null
                || $transaction->provider_checked_at !== null
                || $payout->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                || $payout->ledger_posted_at === null
                || $payout->reservation_released_at !== null
                || $payout->submission_started_at !== null
                || $payout->provider_reference !== null
                || $payout->provider_checked_at !== null
                || ! $this->hasVerifiedFunding($payout)) {
                return [null, null];
            }

            if ($transaction->provider !== null
                && ! hash_equals(strtolower((string) $transaction->provider), $providerId)) {
                throw new RuntimeException('The canonical payout is already assigned to a different provider.');
            }

            $claimedAt = now();
            $transaction->forceFill([
                'provider' => $providerId,
                'provider_submission_claimed_at' => $claimedAt,
                'provider_status' => 'SUBMITTING',
            ])->save();

            $payout->forceFill([
                'submission_started_at' => $claimedAt,
                'provider' => $providerId,
                'provider_status' => 'SUBMITTING',
            ])->save();

            return [$transaction->fresh(), $payout->fresh()];
        }, 3);

        if (! $transaction || ! $payout) {
            return false;
        }

        try {
            $recipient = is_array($transaction->recipient_details)
                ? ($transaction->recipient_details['phone'] ?? $transaction->recipient_reference)
                : $transaction->recipient_reference;
            if (! is_string($recipient) || trim($recipient) === '') {
                throw new RuntimeException('The canonical payout recipient is missing.');
            }
            if ((! is_int($transaction->gross_amount_minor) && ! is_numeric($transaction->gross_amount_minor))
                || (int) $transaction->gross_amount_minor <= 0
                || (! is_int($transaction->recipient_amount_minor) && ! is_numeric($transaction->recipient_amount_minor))
                || (int) $transaction->recipient_amount_minor <= 0) {
                throw new RuntimeException('The canonical payout gross or recipient amount is invalid.');
            }

            $rawResult = $provider->submit([
                'amount' => $this->providerSubmissionAmount($transaction, $providerId),
                'currency' => strtoupper((string) $transaction->currency_code),
                'recipient' => $recipient,
                'description' => 'AFRIK BTC payout ' . $transaction->reference,
                'external_reference' => $transaction->reference,
            ]);

            $result = $rawResult;
            $providerReference = $result['reference'] ?? null;
            $rawStatus = $result['status'] ?? null;
            if (! is_string($rawStatus) || trim($rawStatus) === '') {
                throw new RuntimeException('Payment provider submission response did not include a transaction status.');
            }
            $status = strtoupper(trim($rawStatus));
            if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
                throw new RuntimeException('Payment provider submission response included an unsupported transaction status.');
            }
            $saved = DB::transaction(function () use ($payout, $transaction, $result, $providerReference, $status): BtcMobileMoneyPayout {
                $canonicalLocked = PayoutTransaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
                $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
                if (is_string($providerReference) && $providerReference !== '') {
                    foreach ([$canonicalLocked->provider_reference, $locked->provider_reference] as $existingReference) {
                        if ($existingReference !== null && ! hash_equals((string) $existingReference, $providerReference)) {
                            throw new RuntimeException('Payment provider returned a provider reference that conflicts with the callback already recorded.');
                        }
                    }
                    $canonicalLocked->provider_reference = $providerReference;
                }

                if (! in_array($canonicalLocked->status, [PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED], true)) {
                    $canonicalLocked->provider_status = $status;
                    $canonicalLocked->provider_checked_at = now();
                    $canonicalLocked->provider_response = $this->safeResponse($result);
                    $canonicalLocked->save();
                }

                if (is_string($providerReference) && $providerReference !== '') {
                    $locked->provider_reference = $providerReference;
                }
                if (! in_array($locked->status, [BtcMobileMoneyPayout::STATUS_SETTLED, BtcMobileMoneyPayout::STATUS_FAILED], true)) {
                    $locked->provider_status = $status;
                    $locked->provider_checked_at = now();
                    $locked->provider_response = $this->safeResponse($result);
                    $locked->status = BtcMobileMoneyPayout::STATUS_PROCESSING;
                    $locked->save();
                } else {
                    $locked->save();
                }

                return $locked->fresh();
            }, 3);

            if (in_array($saved->status, [BtcMobileMoneyPayout::STATUS_SETTLED, BtcMobileMoneyPayout::STATUS_FAILED], true)) {
                return true;
            }

            if (in_array($status, ['FAILED', 'SUCCESSFUL'], true)) {
                $canonical = PayoutTransaction::query()
                    ->where('legacy_btc_mobile_money_payout_id', $saved->id)
                    ->firstOrFail();
                $outcome = app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical, $result);
                if ($status === 'FAILED') {
                    $this->settlement->fail($canonical, $outcome);
                } else {
                    $this->settlement->settle($canonical, $outcome);
                }
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);
            $this->recordUncertain($payout, 'Payment provider submission outcome is uncertain. AFRIK will wait up to five minutes for provider feedback and will never resubmit this claimed payout.');
            try {
                $this->activityLogger->log(
                    'bitcoin.mobile_money.submission_response_uncertain',
                    $payout->user,
                    'Payment provider submission response is uncertain. The payout remains processing during the five-minute response window, the BTC debit remains posted, and duplicate submission is blocked.',
                    ['transfer_reference' => $payout->reference]
                );
            } catch (Throwable $loggingException) {
                report($loggingException);
            }
            return false;
        }
    }

    /** Recover durable debit-posted payouts that have not claimed dispatch yet. */
    public function recoverUnclaimed(int $limit = 50): int
    {
        $transactions = PayoutTransaction::query()
            ->where('status', PayoutTransaction::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNotNull('reserved_at')
            ->whereNull('reservation_released_at')
            ->whereNull('provider_submission_claimed_at')
            ->whereNull('provider_reference')
            ->whereNull('provider_checked_at')
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

        $dispatched = 0;
        foreach ($transactions as $transaction) {
            try {
                if ($this->dispatchCanonical((int) $transaction->id)) {
                    $dispatched++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        return $dispatched;
    }

    /** Move overdue submissions to an unknown state without releasing funds or resubmitting. */
    public function markTimedOut(int $limit = 200): int
    {
        $limit = max(1, min(500, $limit));
        $ids = PayoutTransaction::query()
            ->where('status', PayoutTransaction::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNotNull('provider_submission_claimed_at')
            ->where(function ($query): void {
                $query->where(function ($internal): void {
                    $internal->where('funding_source', 'internal')
                        ->where('provider_submission_claimed_at', '<=', now()->subMinutes(2));
                })->orWhere(function ($external): void {
                    $external->where('funding_source', 'external')
                        ->where('provider_submission_claimed_at', '<=', now()->subMinutes(5));
                });
            })
            ->orderBy('id')->limit($limit)->pluck('id');

        $updated = 0;
        foreach ($ids as $id) {
            $changed = DB::transaction(function () use ($id): bool {
                $canonical = PayoutTransaction::query()->whereKey($id)->lockForUpdate()->first();
                if (! $canonical || $canonical->status !== PayoutTransaction::STATUS_PROCESSING
                    || $canonical->provider_submission_claimed_at === null
                    || $canonical->reservation_released_at !== null) {
                    return false;
                }
                $window = $canonical->funding_source === 'internal' ? 2 : 5;
                if ($canonical->provider_submission_claimed_at->gt(now()->subMinutes($window))) {
                    return false;
                }
                $reason = 'No provider feedback was received within the configured response window. The payout is awaiting reconciliation. The BTC debit remains posted and reserved. AFRIK will not submit it again.';
                $canonical->forceFill([
                    'status' => PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                    'failure_reason' => $reason,
                ])->save();

                if ($canonical->legacy_btc_mobile_money_payout_id !== null) {
                    BtcMobileMoneyPayout::query()
                        ->whereKey($canonical->legacy_btc_mobile_money_payout_id)
                        ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
                        ->update(['status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN, 'failure_reason' => $reason]);
                }
                return true;
            }, 3);
            if ($changed) {
                $updated++;
            }
        }
        return $updated;
    }

    /** Poll only executions with a provider reference, using the adapter frozen at dispatch. */
    public function reconcilePending(int $limit = 50): int
    {
        $transactions = PayoutTransaction::query()
            ->whereNotNull('provider_reference')
            ->whereNotNull('provider')
            ->whereIn('status', [
                PayoutTransaction::STATUS_PROCESSING,
                PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH,
            ])
            ->where(function ($query): void {
                $query->whereNull('provider_checked_at')
                    ->orWhere('provider_checked_at', '<=', now()->subMinute());
            })
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

        $reconciled = 0;
        foreach ($transactions as $transaction) {
            try {
                $this->reconcileCanonical($transaction);
                $reconciled++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        return $reconciled;
    }

    /** Legacy compatibility entry point. */
    public function reconcile(BtcMobileMoneyPayout $payout): void
    {
        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->first();
        if ($canonical) {
            $this->reconcileCanonical($canonical);
        }
    }

    /** Reconcile a canonical execution without loading a legacy projection. */
    public function reconcileCanonical(PayoutTransaction $transaction): void
    {
        $canonical = PayoutTransaction::query()->find($transaction->id);
        if (! $canonical || ! $canonical->provider_reference
            || ! in_array($canonical->status, [
                PayoutTransaction::STATUS_PROCESSING,
                PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            return;
        }

        $providerIdentifier = strtolower(trim((string) $canonical->provider));
        if ($providerIdentifier === '') {
            throw new RuntimeException('The canonical payout has no assigned execution adapter for reconciliation.');
        }
        $provider = $this->providers->get($providerIdentifier, false);
        $result = $provider->status((string) $canonical->provider_reference);
        $status = strtoupper(trim((string) ($result['status'] ?? '')));
        if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
            throw new RuntimeException('Provider reconciliation returned an unsupported payout status.');
        }

        $fresh = DB::transaction(function () use ($canonical, $result, $status): ?PayoutTransaction {
            $locked = PayoutTransaction::query()->whereKey($canonical->id)->lockForUpdate()->first();
            if (! $locked || in_array($locked->status, [PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED], true)
                || $locked->reservation_released_at !== null) {
                return null;
            }
            if (isset($result['reference']) && $locked->provider_reference !== null
                && ! hash_equals((string) $locked->provider_reference, (string) $result['reference'])) {
                throw new RuntimeException('Provider reconciliation reference changed during status lookup.');
            }
            if ($locked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                return null;
            }
            $newStatus = in_array($status, ['PENDING', 'PROCESSING'], true)
                && $locked->status === PayoutTransaction::STATUS_PROVIDER_UNKNOWN
                    ? PayoutTransaction::STATUS_PROCESSING
                    : $locked->status;
            $locked->forceFill([
                'provider_status' => $status,
                'provider_checked_at' => now(),
                'provider_response' => $this->safeResponse($result),
                'status' => $newStatus,
            ])->save();

            if ($locked->legacy_btc_mobile_money_payout_id !== null) {
                BtcMobileMoneyPayout::query()
                    ->whereKey($locked->legacy_btc_mobile_money_payout_id)
                    ->whereNotIn('status', [BtcMobileMoneyPayout::STATUS_SETTLED, BtcMobileMoneyPayout::STATUS_FAILED])
                    ->update([
                        'provider_status' => $status,
                        'provider_checked_at' => now(),
                        'provider_response' => json_encode($this->safeResponse($result)),
                        'status' => $newStatus,
                    ]);
            }
            return $locked->fresh();
        }, 3);

        if (! $fresh) {
            return;
        }
        $outcome = app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($fresh, $result);
        if ($status === 'SUCCESSFUL') {
            $this->settlement->settle($fresh, $outcome);
        } elseif ($status === 'FAILED') {
            $this->settlement->fail($fresh, $outcome);
        }
    }

    private function currencyForCountry(string $country): string
    {
        $map = (array) config('middleware.market.currency_by_country', []);
        $currency = strtoupper(trim((string) ($map[strtoupper(trim($country))] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new RuntimeException('No payout currency is configured for the payout country.');
        }
        return $currency;
    }

    private function hasVerifiedFunding(BtcMobileMoneyPayout $payout): bool
    {
        if (! in_array($payout->wallet_source, ['onchain', 'lightning'], true)
            || ! in_array($payout->funding_source, ['internal', 'external'], true)) {
            return false;
        }

        if ($payout->funding_source === 'internal') {
            return $payout->authorized_at !== null && $payout->reserved_at !== null;
        }

        if ($payout->wallet_source === 'onchain') {
            return $payout->payment_bitcoin_transaction_id !== null
                && $payout->payment_credited_at !== null
                && (int) $payout->received_amount_sats === (int) $payout->amount_sats
                && $payout->funding_status === 'exact_amount_credited';
        }

        return $payout->lightning_payment_hash !== null
            && $payout->lightning_invoice_state === 'SETTLED'
            && $payout->lightning_settled_at !== null
            && $payout->payment_credited_at !== null
            && (int) $payout->received_amount_sats === (int) $payout->amount_sats
            && (int) $payout->lightning_amount_msat === (int) $payout->amount_sats * 1000;
    }

    private function recordUncertain(BtcMobileMoneyPayout $payout, string $reason): void
    {
        // Keep the payout processing during the five-minute response window.
        // Do not release the reservation or refund: the provider may already
        // have accepted the withdrawal even when our HTTP response was lost.
        DB::transaction(function () use ($payout, $reason): void {
            $canonical = PayoutTransaction::query()
                ->where('legacy_btc_mobile_money_payout_id', $payout->id)
                ->lockForUpdate()->first();
            $legacy = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->first();
            if (! $canonical || ! $legacy || ! in_array($canonical->status, [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            ], true)) {
                return;
            }
            $canonical->failure_reason = $reason;
            $canonical->save();
            $legacy->failure_reason = $reason;
            $legacy->save();
        }, 3);
    }


    /**
     * CamPay deducts its transfer charge from the amount submitted to its
     * withdrawal API. For quotes created under the immutable recipient-add-on
     * policy, submit recipient + provider fee so the beneficiary receives the
     * exact authorized recipient amount. All other providers and historical
     * quotes retain their existing submission amount.
     */
    private function providerSubmissionAmount(PayoutTransaction $transaction, string $providerId): int
    {
        $recipientAmount = (int) $transaction->recipient_amount_minor;
        if ($recipientAmount <= 0) {
            throw new RuntimeException('The canonical recipient amount is invalid.');
        }

        $snapshot = is_array($transaction->quote_snapshot) ? $transaction->quote_snapshot : [];
        $policy = trim((string) ($snapshot['provider_fee_policy'] ?? ''));
        if ($policy !== 'campay_cameroon_xaf_recipient_add_on_v1') {
            return $recipientAmount;
        }

        if ($providerId !== 'campay'
            || strtoupper((string) $transaction->country_code) !== 'CM'
            || strtoupper((string) $transaction->currency_code) !== 'XAF'
            || strtolower((string) $transaction->payout_rail) !== 'mobile_money'
            || ($snapshot['provider_fee_basis'] ?? null) !== 'recipient_amount_minor') {
            throw new RuntimeException('The CamPay recipient-add-on fee policy does not match the payout corridor.');
        }

        $providerFee = (int) $transaction->provider_fee_minor;
        $platformFee = (int) $transaction->platform_fee_minor;
        $grossAmount = (int) $transaction->gross_amount_minor;
        if ($providerFee < 0 || $platformFee < 0
            || $recipientAmount > PHP_INT_MAX - $providerFee
            || $recipientAmount + $providerFee > PHP_INT_MAX - $platformFee
            || $recipientAmount + $providerFee + $platformFee !== $grossAmount) {
            throw new RuntimeException('The immutable CamPay payout fee snapshot is inconsistent.');
        }

        return $recipientAmount + $providerFee;
    }

    private function safeResponse(array $response): array
    {
        unset($response['token'], $response['password'], $response['authorization'], $response['signature']);
        return $response;
    }
}
