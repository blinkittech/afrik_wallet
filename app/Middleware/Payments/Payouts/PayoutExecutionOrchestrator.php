<?php

namespace App\Middleware\Payments\Payouts;

use App\Jobs\DispatchBtcMobileMoneyPayoutJob;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Core\Contracts\Payments\PayoutSettlementGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The single provider submission boundary for every BTC-to-Mobile-Money route.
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

        $providerIdentifier = PayoutProviderRegistry::defaultIdentifier();
        if ($providerIdentifier === '') {
            throw new RuntimeException('No default payout adapter is configured.');
        }
        $provider = $this->providers->get($providerIdentifier);
        $country = strtoupper(trim((string) config('middleware.market.base_country', '')));
        $currency = $this->currencyForCountry($country);
        if (! in_array($country, array_map('strtoupper', $provider->countries()), true)
            || ! in_array($currency, array_map('strtoupper', $provider->currencies()), true)) {
            throw new RuntimeException('The configured default payout adapter does not support the base market.');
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
            if (! is_int($transaction->gross_amount_minor) && ! is_numeric($transaction->gross_amount_minor)) {
                throw new RuntimeException('The canonical payout amount is invalid.');
            }

            $rawResult = $provider->submit([
                'amount' => (int) $transaction->gross_amount_minor,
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
        $payouts = PayoutTransaction::query()
            ->with('legacyMobileMoneyPayout')
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNull('reservation_released_at')
            ->whereNull('provider_submission_claimed_at')
            ->whereNull('provider_reference')
            ->whereNull('provider_checked_at')
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get()
            ->map(fn (PayoutTransaction $transaction) => $transaction->legacyMobileMoneyPayout)
            ->filter();

        $dispatched = 0;
        foreach ($payouts as $payout) {
            try {
                if ($this->dispatch((int) $payout->id)) {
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
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNotNull('provider_submission_claimed_at')
            ->where(function ($query) {
                $query->where(function ($internal) {
                    $internal->where('funding_source', 'internal')
                        ->where('provider_submission_claimed_at', '<=', now()->subMinutes(2));
                })->orWhere(function ($external) {
                    $external->where('funding_source', 'external')
                        ->where('provider_submission_claimed_at', '<=', now()->subMinutes(5));
                });
            })
            ->orderBy('id')->limit($limit)->pluck('id');

        $updated = 0;
        foreach ($ids as $id) {
            $changed = DB::transaction(function () use ($id): bool {
                $canonical = PayoutTransaction::query()->whereKey($id)->lockForUpdate()->first();
                if (! $canonical || $canonical->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                    || $canonical->provider_submission_claimed_at === null) {
                    return false;
                }
                $legacy = BtcMobileMoneyPayout::query()
                    ->whereKey($canonical->legacy_btc_mobile_money_payout_id)
                    ->lockForUpdate()->first();
                if (! $legacy || $legacy->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                    || $legacy->reservation_released_at !== null) {
                    return false;
                }
                $claimedAt = $canonical->provider_submission_claimed_at;
                $window = $canonical->funding_source === 'internal' ? 2 : 5;
                if ($claimedAt->gt(now()->subMinutes($window))) {
                    return false;
                }
                $reason = 'No provider feedback was received within the configured response window. The payout is awaiting reconciliation. The BTC debit remains posted and reserved. AFRIK will not submit it again.';
                $canonical->forceFill(['status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN, 'failure_reason' => $reason])->save();
                $legacy->forceFill(['status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN, 'failure_reason' => $reason])->save();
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
        $payouts = PayoutTransaction::query()
            ->with('legacyMobileMoneyPayout')
            ->whereNotNull('provider_reference')
            ->whereIn('status', [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ])
            ->where(function ($query) {
                $query->whereNull('provider_checked_at')
                    ->orWhere('provider_checked_at', '<=', now()->subMinute());
            })
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get()
            ->map(fn (PayoutTransaction $transaction) => $transaction->legacyMobileMoneyPayout)
            ->filter();

        $reconciled = 0;
        foreach ($payouts as $payout) {
            try {
                $this->reconcile($payout);
                $reconciled++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        return $reconciled;
    }

    /** Reconcile an existing execution without ever submitting it again. */
    public function reconcile(BtcMobileMoneyPayout $payout): void
    {
        if (! in_array($payout->status, [
            BtcMobileMoneyPayout::STATUS_PROCESSING,
            BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
        ], true)) {
            return;
        }

        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->id)
            ->first();
        if (! $canonical || ! $canonical->provider_reference
            || ! in_array($canonical->status, [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            return;
        }
        $providerIdentifier = strtolower(trim((string) $canonical->provider));
        if ($providerIdentifier === '') {
            throw new RuntimeException('The canonical payout has no assigned execution adapter for reconciliation.');
        }
        $provider = $this->providers->get($providerIdentifier, false);
        $rawResult = $provider->status((string) $canonical->provider_reference);
        $result = $rawResult;
        $status = strtoupper(trim((string) ($result['status'] ?? '')));
        if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
            throw new RuntimeException('Provider reconciliation returned an unsupported payout status.');
        }

        $fresh = DB::transaction(function () use ($payout, $canonical, $result, $status): ?BtcMobileMoneyPayout {
            $canonicalLocked = PayoutTransaction::query()->whereKey($canonical->id)->lockForUpdate()->first();
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->first();
            if (! $canonicalLocked || ! $locked || in_array($canonicalLocked->status, [
                PayoutTransaction::STATUS_SETTLED,
                PayoutTransaction::STATUS_FAILED,
            ], true) || $canonicalLocked->reservation_released_at !== null) {
                return null;
            }
            if ($canonicalLocked->provider_reference !== null
                && isset($result['reference'])
                && ! hash_equals((string) $canonicalLocked->provider_reference, (string) $result['reference'])) {
                throw new RuntimeException('Provider reconciliation reference changed during status lookup.');
            }
            if ($canonicalLocked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                return null;
            }
            if ($locked->provider !== null && $canonicalLocked->provider !== null
                && ! hash_equals(strtolower((string) $canonicalLocked->provider), strtolower((string) $locked->provider))) {
                throw new RuntimeException('Legacy provider assignment conflicts with the canonical execution provider.');
            }
            if ($locked->provider_reference !== null && $canonicalLocked->provider_reference !== null
                && ! hash_equals((string) $canonicalLocked->provider_reference, (string) $locked->provider_reference)) {
                throw new RuntimeException('Legacy provider reference conflicts with the canonical execution reference.');
            }

            $locked->provider = $canonicalLocked->provider;
            $locked->provider_reference = $canonicalLocked->provider_reference;

            $newStatus = in_array($status, ['PENDING', 'PROCESSING'], true)
                && $canonicalLocked->status === BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
                    ? BtcMobileMoneyPayout::STATUS_PROCESSING
                    : $canonicalLocked->status;
            $canonicalLocked->forceFill([
                'provider_status' => $status,
                'provider_checked_at' => now(),
                'provider_response' => $this->safeResponse($result),
                'status' => $newStatus,
            ])->save();
            $locked->forceFill([
                'provider_status' => $status,
                'provider_checked_at' => now(),
                'provider_response' => $this->safeResponse($result),
                'status' => $newStatus,
            ])->save();
            return $locked->fresh();
        }, 3);

        if (! $fresh) {
            return;
        }
        $canonical = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $fresh->id)
            ->firstOrFail();
        $outcome = app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($canonical, $result);
        if ($status === 'SUCCESSFUL') {
            $this->settlement->settle($canonical, $outcome);
        } elseif ($status === 'FAILED') {
            $this->settlement->fail($canonical, $outcome);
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

    private function safeResponse(array $response): array
    {
        unset($response['token'], $response['password'], $response['authorization'], $response['signature']);
        return $response;
    }
}
