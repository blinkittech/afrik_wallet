<?php

namespace App\Middleware\Payments\Payouts;

use App\Jobs\DispatchBtcMobileMoneyPayoutJob;
use App\Models\BtcMobileMoneyPayout;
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
        if (! PayoutProviderRegistry::defaultEnabled()) {
            throw new RuntimeException('The configured payout execution route is disabled.');
        }

        $providerIdentifier = PayoutProviderRegistry::defaultIdentifier();
        if ($providerIdentifier === '') {
            throw new RuntimeException('No default payout adapter is configured.');
        }
        $provider = $this->providers->get($providerIdentifier);
        $country = strtoupper(trim((string) ($payout?->country_code ?? config('middleware.market.base_country', ''))));
        $currency = $this->currencyForCountry($country);
        if (! in_array($country, array_map('strtoupper', $provider->countries()), true)) {
            throw new RuntimeException('The configured payout adapter does not support the requested country.');
        }
        if (! in_array($currency, array_map('strtoupper', $provider->currencies()), true)) {
            throw new RuntimeException('The configured payout adapter does not support the requested payout currency.');
        }
        if ($payout !== null
            && ! in_array(strtoupper((string) $payout->operator), array_map('strtoupper', $provider->operators()), true)) {
            throw new RuntimeException('The configured payout adapter does not support the requested operator.');
        }
    }

    public function dispatch(int $payoutId): bool
    {
        // Provider selection belongs exclusively to Middleware. The payout
        // request and public API never choose an adapter.
        $providerIdentifier = PayoutProviderRegistry::defaultIdentifier();
        $candidate = BtcMobileMoneyPayout::query()->find($payoutId);
        if (! $candidate) {
            return false;
        }
        $this->assertReady($candidate);
        $provider = $this->providers->get($providerIdentifier);

        $payout = DB::transaction(function () use ($payoutId, $provider): ?BtcMobileMoneyPayout {
            $payout = BtcMobileMoneyPayout::query()->whereKey($payoutId)->lockForUpdate()->first();
            if (! $payout
                || $payout->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                || $payout->ledger_posted_at === null
                || $payout->reservation_released_at !== null
                || $payout->submission_started_at !== null
                || $payout->provider_reference !== null
                || $payout->provider_checked_at !== null
                || ! $this->hasVerifiedFunding($payout)) {
                return null;
            }

            // This timestamp is the durable one-time provider dispatch claim.
            $payout->forceFill([
                'submission_started_at' => now(),
                'provider' => strtolower($provider->identifier()),
                'provider_status' => 'SUBMITTING',
            ])->save();

            return $payout->fresh();
        }, 3);

        if (! $payout) {
            return false;
        }

        try {
            $rawResult = $provider->submit([
                'amount' => (int) $payout->gross_xaf,
                'currency' => $this->currencyForCountry((string) $payout->country_code),
                'recipient' => $payout->recipient_phone,
                'description' => 'AFRIK BTC to ' . $payout->operator . ' Mobile Money ' . $payout->reference,
                // Stable AFRIK reference. The selected provider receives the same reference on
                // every supported reconciliation and callback path.
                'external_reference' => $payout->reference,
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
            $saved = DB::transaction(function () use ($payout, $result, $providerReference, $status): BtcMobileMoneyPayout {
                $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
                if (is_string($providerReference) && $providerReference !== '') {
                    if ($locked->provider_reference !== null
                        && ! hash_equals((string) $locked->provider_reference, $providerReference)) {
                        throw new RuntimeException('Payment provider returned a provider reference that conflicts with the callback already recorded.');
                    }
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

            if ($saved->status === BtcMobileMoneyPayout::STATUS_SETTLED
                || $saved->status === BtcMobileMoneyPayout::STATUS_FAILED) {
                return true;
            }

            // The provider reference is a response identifier, not a
            // prerequisite for submission or for matching the payout. AFRIK's
            // own reference was sent as external_reference and is the durable
            // idempotency/reconciliation key. A complete SUCCESSFUL/FAILED
            // response can be validated and finalized even if the provider
            // reference is omitted. Pending responses without it wait for the
            // callback or the five-minute no-feedback timeout.
            if ($status === 'FAILED') {
                $this->settlement->fail($saved, app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($saved, $result));
            } elseif ($status === 'SUCCESSFUL') {
                $this->settlement->settle($saved, app(PayoutExecutionOutcomeFactory::class)->fromProviderResult($saved, $result));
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
        $payouts = BtcMobileMoneyPayout::query()
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNull('reservation_released_at')
            ->whereNull('submission_started_at')
            ->whereNull('provider_reference')
            ->whereNull('provider_checked_at')
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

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
        $ids = BtcMobileMoneyPayout::query()
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNotNull('submission_started_at')
            ->where(function ($query) {
                $query->where(function ($internal) {
                    $internal->where('funding_source', 'internal')
                        ->where('submission_started_at', '<=', now()->subMinutes(2));
                })->orWhere(function ($external) {
                    $external->where('funding_source', 'external')
                        ->where('submission_started_at', '<=', now()->subMinutes(5));
                });
            })
            ->orderBy('id')->limit($limit)->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return BtcMobileMoneyPayout::query()->whereIn('id', $ids)
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->update([
                'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                'failure_reason' => 'No provider feedback was received within the configured response window. The payout is awaiting reconciliation. The BTC debit remains posted and reserved. AFRIK will not submit it again.',
                'updated_at' => now(),
            ]);
    }

    /** Poll only executions with a provider reference, using the adapter frozen at dispatch. */
    public function reconcilePending(int $limit = 50): int
    {
        $payouts = BtcMobileMoneyPayout::query()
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
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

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
        if (! $payout->provider_reference
            || ! in_array($payout->status, [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            return;
        }

        $providerIdentifier = strtolower(trim((string) $payout->provider));
        if ($providerIdentifier === '') {
            throw new RuntimeException('The payout has no assigned execution adapter for reconciliation.');
        }
        $provider = $this->providers->get($providerIdentifier, false);
        $rawResult = $provider->status((string) $payout->provider_reference);
        $result = $rawResult;
        $status = strtoupper(trim((string) ($result['status'] ?? '')));
        if (! in_array($status, ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED'], true)) {
            throw new RuntimeException('Provider reconciliation returned an unsupported payout status.');
        }

        $fresh = DB::transaction(function () use ($payout, $result, $status): ?BtcMobileMoneyPayout {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->first();
            if (! $locked || in_array($locked->status, [
                BtcMobileMoneyPayout::STATUS_SETTLED,
                BtcMobileMoneyPayout::STATUS_FAILED,
            ], true) || $locked->reservation_released_at !== null) {
                return null;
            }
            if ($locked->provider_reference !== null
                && isset($result['reference'])
                && ! hash_equals((string) $locked->provider_reference, (string) $result['reference'])) {
                throw new RuntimeException('Provider reconciliation reference changed during status lookup.');
            }
            if ($locked->provider_status === 'SUCCESSFUL' && $status !== 'SUCCESSFUL') {
                return null;
            }

            $locked->forceFill([
                'provider_status' => $status,
                'provider_checked_at' => now(),
                'provider_response' => $this->safeResponse($result),
                'status' => in_array($status, ['PENDING', 'PROCESSING'], true)
                    && $locked->status === BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
                        ? BtcMobileMoneyPayout::STATUS_PROCESSING
                        : $locked->status,
            ])->save();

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
        BtcMobileMoneyPayout::query()->whereKey($payout->id)
            ->whereIn('status', [BtcMobileMoneyPayout::STATUS_PROCESSING, BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN])
            ->update([
                'failure_reason' => $reason,
                'updated_at' => now(),
            ]);
    }

    private function safeResponse(array $response): array
    {
        unset($response['token'], $response['password'], $response['authorization'], $response['signature']);
        return $response;
    }
}
