<?php

namespace App\Middleware\Payments\Payouts;

use App\Jobs\DispatchBtcMobileMoneyPayoutJob;
use App\Models\BtcMobileMoneyPayout;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Contracts\Providers\PayoutProvider;
use App\Middleware\Providers\Registry\PayoutProviderRegistry;
use App\Services\Providers\FiatPayoutResultNormalizer;
use App\Middleware\Contracts\Payments\PayoutSettlement;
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
        private readonly PayoutSettlement $settlement,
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

    public function dispatch(int $payoutId): bool
    {
        // Provider selection belongs exclusively to Middleware. The payout
        // request and public API never choose an adapter.
        $providerIdentifier = strtolower(trim((string) config('middleware.market.default_provider', '')));
        if ($providerIdentifier === '') {
            throw new RuntimeException('No default fiat payout adapter is configured.');
        }
        $provider = $this->providers->get($providerIdentifier);

        $payout = DB::transaction(function () use ($payoutId): ?BtcMobileMoneyPayout {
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
                'currency' => 'XAF',
                'recipient' => $payout->recipient_phone,
                'description' => 'AFRIK BTC to ' . $payout->operator . ' Mobile Money ' . $payout->reference,
                // Stable AFRIK reference. The selected provider receives the same reference on
                // every supported reconciliation and callback path.
                'external_reference' => $payout->reference,
            ]);

            $result = $provider instanceof FiatPayoutResultNormalizer
                ? $provider->normalizeResult($rawResult)
                : $rawResult;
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
                $this->settlement->fail($saved, $result);
            } elseif ($status === 'SUCCESSFUL') {
                $this->settlement->settle($saved, $result);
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
