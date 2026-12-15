<?php

namespace App\Services\Bitcoin;

use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Core\Payments\ValueObjects\PayoutExecutionStatus;
use App\Middleware\Compliance\Limits\PayoutLimitReservationService;
use App\Models\BitcoinNotificationEvent;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\PayoutTransaction;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Provider-neutral BTC ledger settlement and compensating-refund service. */
final class PayoutSettlementService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly DeveloperWebhookEventDispatcher $webhookDispatcher,
    ) {
    }

    /**
     * Post the canonical payout debit before provider submission. This method
     * supports transactions created without a legacy Mobile Money projection.
     */
    public function debitForDispatch(PayoutTransaction $transaction): bool
    {
        return DB::transaction(function () use ($transaction): bool {
            $canonical = PayoutTransaction::query()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail();
            if ($canonical->status !== PayoutTransaction::STATUS_PROCESSING
                || $canonical->authorized_at === null
                || $canonical->reserved_at === null
                || $canonical->reservation_released_at !== null
                || $canonical->funding_source !== 'internal'
                || ! in_array($canonical->wallet_source, ['onchain', 'lightning'], true)
                || (int) $canonical->amount_sats < 1) {
                throw new RuntimeException('Canonical payout is not authorized and funded for ledger debit.');
            }

            $limitReservation = \App\Models\TransactionLimitReservation::query()
                ->where('transaction_type', 'btc_fiat_payout')
                ->where('transaction_reference', $canonical->reference)
                ->lockForUpdate()->first();
            if (! $limitReservation
                || $limitReservation->status !== \App\Models\TransactionLimitReservation::RESERVED
                || (string) $limitReservation->user_id !== (string) $canonical->user_id
                || (int) $limitReservation->amount !== (int) $canonical->recipient_amount_minor
                || strtoupper((string) $limitReservation->denomination) !== strtoupper((string) $canonical->currency_code)
                || strtoupper((string) $limitReservation->country_code) !== strtoupper((string) $canonical->country_code)) {
                throw new RuntimeException('The canonical payout has no matching active shared compliance-limit reservation.');
            }

            [$userAccount, $custodyAccount] = $this->ledgerAccounts($canonical);
            $existing = LedgerTransaction::query()
                ->where('reference', 'btc-payout:' . $canonical->reference)
                ->lockForUpdate()->first();
            if ($existing) {
                $this->assertJournal($existing, 'btc_fiat_payout_debit', $canonical, [
                    ['account_id' => $userAccount->id, 'direction' => 'debit'],
                    ['account_id' => $custodyAccount->id, 'direction' => 'credit'],
                ]);
                $canonical->forceFill(['ledger_posted_at' => $existing->posted_at])->save();
                return false;
            }

            $postedBalance = app(BitcoinUserBalanceService::class)->getPostedBalanceForAccount($userAccount);
            $reservedBitcoin = (int) \App\Models\BitcoinPayout::query()
                ->where('user_id', $canonical->user_id)->where('network', $canonical->network)
                ->reservingBalance()->sum('total_debit_sats');
            $reservedLegacyFiat = (int) BtcMobileMoneyPayout::query()
                ->where('user_id', $canonical->user_id)->where('network', $canonical->network)
                ->reservingBalance()->sum('amount_sats');
            $reservedCanonicalFiat = (int) PayoutTransaction::query()
                ->where('user_id', $canonical->user_id)->where('network', $canonical->network)
                ->whereNull('legacy_btc_mobile_money_payout_id')->whereKeyNot($canonical->getKey())
                ->reservingBalance()->sum('amount_sats');
            $reservedLightning = (int) \App\Models\LightningPayment::query()
                ->where('user_id', $canonical->user_id)->where('network', $canonical->network)
                ->reservingBalance()->sum('total_debit_sats');
            $available = max(0, $postedBalance - $reservedBitcoin - $reservedLegacyFiat - $reservedCanonicalFiat - $reservedLightning);
            if ((int) $canonical->amount_sats > $available) {
                throw new RuntimeException('Canonical payout exceeds the available BTC balance after active reservations.');
            }

            $journal = LedgerTransaction::query()->create([
                'reference' => 'btc-payout:' . $canonical->reference,
                'type' => 'btc_fiat_payout_debit',
                'asset' => 'BTC',
                'network' => $canonical->network,
                'description' => 'BTC debit for canonical local-fiat payout.',
                'metadata' => [
                    'payout_transaction_id' => $canonical->id,
                    'payout_reference' => $canonical->reference,
                    'country_code' => $canonical->country_code,
                    'currency_code' => $canonical->currency_code,
                    'payout_rail' => $canonical->payout_rail,
                    'amount_sats' => (int) $canonical->amount_sats,
                ],
                'posted_at' => now(),
            ]);
            LedgerEntry::query()->create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $userAccount->id,
                'direction' => 'debit',
                'amount_sats' => $canonical->amount_sats,
            ]);
            LedgerEntry::query()->create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $custodyAccount->id,
                'direction' => 'credit',
                'amount_sats' => $canonical->amount_sats,
            ]);
            $canonical->forceFill(['ledger_posted_at' => $journal->posted_at])->save();

            $this->activityLogger->log('bitcoin.fiat_payout.debited', $canonical->user,
                'BTC was debited from the customer ledger before provider submission.', [
                    'payout_reference' => $canonical->reference,
                    'payout_transaction_id' => $canonical->id,
                    'ledger_transaction_id' => $journal->id,
                    'amount_sats' => (int) $canonical->amount_sats,
                    'country_code' => $canonical->country_code,
                    'currency_code' => $canonical->currency_code,
                    'payout_rail' => $canonical->payout_rail,
                ]);
            return true;
        }, 3);
    }

    /** Validate the canonical BTC debit journal before any provider submission. */
    public function assertDebitPosted(PayoutTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $canonical = PayoutTransaction::query()
                ->whereKey($transaction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($canonical->ledger_posted_at === null) {
                throw new RuntimeException('The canonical payout BTC debit has not been posted.');
            }

            $journal = $this->debitJournal($canonical);
            if ($journal->posted_at === null) {
                throw new RuntimeException('The canonical payout BTC debit journal is not posted.');
            }
            if (! $this->sameTimestamp($canonical->ledger_posted_at, $journal->posted_at)) {
                throw new RuntimeException('Canonical payout debit timestamp does not match its ledger journal.');
            }
        }, 3);
    }

    public function settle(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): bool
    {
        return DB::transaction(function () use ($transaction, $outcome): bool {
            [$canonical, $legacy] = $this->lockAndValidate($transaction);
            $this->assertOutcome($canonical, $outcome, PayoutExecutionStatus::SUCCESSFUL);
            if ($canonical->status === PayoutTransaction::STATUS_SETTLED) {
                return false;
            }
            $this->assertFinalizable($canonical);

            if ($canonical->ledger_posted_at === null) {
                throw new RuntimeException('A payout cannot be settled until its canonical BTC debit is posted.');
            }

            $this->assertDebitJournal($canonical);
            if ($outcome->recipientAmount === null
                || $outcome->recipientAmount !== (int) $canonical->recipient_amount_minor) {
                $reason = sprintf(
                    'The execution system reported success, but its recipient amount (%s %s) does not match AFRIK authorized payout (%d %s). The BTC debit remains posted and reserved. No automatic refund or second payout is allowed.',
                    $outcome->recipientAmount === null ? 'missing/invalid' : (string) $outcome->recipientAmount,
                    strtoupper((string) $canonical->currency_code),
                    (int) $canonical->recipient_amount_minor,
                    strtoupper((string) $canonical->currency_code),
                );

                $canonical->forceFill([
                    'status' => PayoutTransaction::STATUS_AMOUNT_MISMATCH,
                    'failure_reason' => $reason,
                ])->save();
                if ($legacy) {
                    $legacy->forceFill([
                        'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                        'failure_reason' => $reason,
                    ])->saveQuietly();
                }

                $this->activityLogger->log(
                    'bitcoin.mobile_money.provider_success_amount_mismatch',
                    $canonical->user,
                    'The provider reported success, but the recipient amount differs from the authorized payout. The BTC debit remains posted for reconciliation.',
                    [
                        'transfer_reference' => $canonical->reference,
                        'currency' => $canonical->currency_code,
                        'expected_recipient_amount_minor' => (int) $canonical->recipient_amount_minor,
                        'reported_recipient_amount_minor' => $outcome->recipientAmount,
                    ]
                );

                return false;
            }

            $now = now();
            $canonical->forceFill([
                'status' => PayoutTransaction::STATUS_SETTLED,
                'settled_at' => $canonical->settled_at ?? $now,
                'ledger_posted_at' => $canonical->ledger_posted_at ?? $now,
                'reservation_released_at' => $now,
                'failure_reason' => null,
            ])->save();
            if ($legacy) {
                $legacy->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_SETTLED,
                    'provider_status' => 'SUCCESSFUL',
                    'settled_at' => $legacy->settled_at ?? $now,
                    'ledger_posted_at' => $legacy->ledger_posted_at ?? $now,
                    'reservation_released_at' => $now,
                    'failure_reason' => null,
                ])->saveQuietly();
            }

            app(PayoutLimitReservationService::class)->consume($canonical);
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->consume('btc_fiat_payout', $canonical->reference);
            $this->recordNotification($canonical, 'mobile_money_payout_settled', [
                'reference' => $canonical->reference,
                'amount_sats' => (int) $canonical->amount_sats,
                'recipient_amount_minor' => (int) $canonical->recipient_amount_minor,
                'currency' => $canonical->currency_code,
            ]);
            $this->webhookDispatcher->dispatchPayoutTransactionSettled($canonical->fresh());
            $this->activityLogger->log(
                'bitcoin.mobile_money.settled',
                $canonical->user,
                'The provider confirmed the payout. The previously posted BTC debit is finalized.',
                [
                    'transfer_reference' => $canonical->reference,
                    'ledger_transaction_id' => $this->debitJournal($canonical)->id,
                    'amount_sats' => (int) $canonical->amount_sats,
                    'recipient_amount_minor' => (int) $canonical->recipient_amount_minor,
                    'currency' => $canonical->currency_code,
                    'operator' => $canonical->operator,
                    'payout_rail' => $canonical->payout_rail,
                ]
            );

            return true;
        }, 3);
    }

    public function fail(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): void
    {
        DB::transaction(function () use ($transaction, $outcome): void {
            [$canonical, $legacy] = $this->lockAndValidate($transaction);
            $this->assertOutcome($canonical, $outcome, PayoutExecutionStatus::FAILED);
            if ($canonical->status === PayoutTransaction::STATUS_FAILED
                && $canonical->refunded_at !== null
                && $canonical->reservation_released_at !== null) {
                return;
            }
            $this->assertFinalizable($canonical);

            if ($canonical->ledger_posted_at === null) {
                throw new RuntimeException('A payout cannot be finalized as failed until its original BTC debit is posted.');
            }

            $this->assertDebitJournal($canonical);
            $refund = $this->postRefundJournal($canonical);
            $now = $refund->posted_at ?? now();
            $reason = 'The provider confirmed that the payout failed. The BTC debit was refunded to the user ledger.';

            $canonical->forceFill([
                'status' => PayoutTransaction::STATUS_FAILED,
                'refunded_at' => $canonical->refunded_at ?? $now,
                'reservation_released_at' => $now,
                'failure_reason' => $reason,
            ])->save();
            if ($legacy) {
                $legacy->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                    'provider_status' => 'FAILED',
                    'refunded_at' => $legacy->refunded_at ?? $now,
                    'reservation_released_at' => $now,
                    'failure_reason' => $reason,
                ])->saveQuietly();
            }

            app(PayoutLimitReservationService::class)->release($canonical, 'Confirmed payout failure and BTC refund were posted.');
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('btc_fiat_payout', $canonical->reference, 'Provider confirmed failure and BTC refund was posted.');
            $this->recordNotification($canonical, 'mobile_money_payout_failed', [
                'reference' => $canonical->reference,
                'amount_sats' => (int) $canonical->amount_sats,
                'recipient_amount_minor' => (int) $canonical->recipient_amount_minor,
                'currency' => $canonical->currency_code,
            ]);
            $this->webhookDispatcher->dispatchPayoutTransactionFailed($canonical->fresh());
            $this->activityLogger->log(
                'bitcoin.mobile_money.failed',
                $canonical->user,
                'The provider confirmed a failed payout. BTC was refunded through a compensating ledger journal.',
                [
                    'transfer_reference' => $canonical->reference,
                    'refund_journal_id' => $refund->id,
                    'refunded_at' => $now->toIso8601String(),
                    'amount_sats' => (int) $canonical->amount_sats,
                ]
            );
        }, 3);
    }

    /** @return array{PayoutTransaction, ?BtcMobileMoneyPayout} */
    private function lockAndValidate(PayoutTransaction $transaction): array
    {
        $canonical = PayoutTransaction::query()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail();
        $legacy = null;

        // The legacy Mobile Money row is an optional compatibility projection.
        // It may be checked and mirrored when present, but never gates canonical
        // financial settlement or refund processing.
        if ($canonical->legacy_btc_mobile_money_payout_id !== null) {
            $legacy = BtcMobileMoneyPayout::query()
                ->whereKey($canonical->legacy_btc_mobile_money_payout_id)
                ->lockForUpdate()
                ->first();

        }

        if ($canonical->provider === null || trim((string) $canonical->provider) === '') {
            throw new RuntimeException('Canonical payout provider assignment is missing.');
        }

        // The original double-entry debit journal, not a legacy timestamp, is
        // authoritative evidence that BTC funding was posted.
        if ($canonical->ledger_posted_at === null) {
            $journal = $this->debitJournal($canonical);
            if ($journal->posted_at === null) {
                throw new RuntimeException('The original BTC payout debit journal is not posted.');
            }
            $canonical->forceFill(['ledger_posted_at' => $journal->posted_at])->save();
            if ($legacy && $legacy->ledger_posted_at === null) {
                $legacy->forceFill(['ledger_posted_at' => $journal->posted_at])->saveQuietly();
            }
        } else {
            $journal = $this->debitJournal($canonical);
            if ($journal->posted_at !== null && ! $this->sameTimestamp($canonical->ledger_posted_at, $journal->posted_at)) {
                throw new RuntimeException('Canonical payout ledger timestamp conflicts with the verified debit journal.');
            }
        }

        return [$canonical, $legacy];
    }

    private function sameTimestamp($left, $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $left->equalTo($right);
    }

    private function assertOutcome(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome, PayoutExecutionStatus $expected): void
    {
        if ($outcome->status !== $expected
            || ! hash_equals((string) $transaction->reference, $outcome->payoutReference)
            || strtoupper((string) $transaction->currency_code) !== strtoupper($outcome->currency)) {
            throw new RuntimeException('Payout outcome does not match the canonical payout transaction.');
        }

        $recipient = is_array($transaction->recipient_details)
            ? (string) ($transaction->recipient_details['phone'] ?? $transaction->recipient_reference ?? '')
            : (string) $transaction->recipient_reference;
        if ($outcome->recipientPhone !== null
            && preg_replace('/\D+/', '', $recipient) !== preg_replace('/\D+/', '', $outcome->recipientPhone)) {
            throw new RuntimeException('Payout outcome recipient does not match the canonical payout transaction.');
        }
        if ($outcome->operator !== null
            && strtoupper((string) $transaction->operator) !== strtoupper($outcome->operator)) {
            throw new RuntimeException('Payout outcome operator does not match the canonical payout transaction.');
        }
    }

    private function assertFinalizable(PayoutTransaction $transaction): void
    {
        if ($transaction->reservation_released_at !== null
            || ! in_array($transaction->status, [
                PayoutTransaction::STATUS_PROCESSING,
                PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            throw new RuntimeException('A finalized, released or unsubmitted payout cannot be settled.');
        }
        if (! in_array($transaction->wallet_source, ['onchain', 'lightning'], true)
            || ! in_array($transaction->funding_source, ['internal', 'external'], true)
            || (int) $transaction->amount_sats <= 0) {
            throw new RuntimeException('Canonical payout BTC funding context is invalid.');
        }
    }

    private function ledgerAccounts(PayoutTransaction $transaction): array
    {
        $userCode = sprintf('BTC:USER:%s:%s', $transaction->user_id, $transaction->network);
        $custodyCode = $transaction->wallet_source === 'lightning'
            ? 'BTC:LIGHTNING:CUSTODY:' . $transaction->network
            : 'BTC:CUSTODY:' . $transaction->network;
        $user = LedgerAccount::query()->where('code', $userCode)->lockForUpdate()->first();
        $custody = LedgerAccount::query()->where('code', $custodyCode)->lockForUpdate()->first();

        if (! $user || ! $custody
            || (string) $user->user_id !== (string) $transaction->user_id
            || (int) $user->wallet_id !== (int) $transaction->wallet_id
            || $user->account_type !== 'liability' || $user->asset !== 'BTC'
            || $user->network !== $transaction->network || $user->status !== 'active'
            || $custody->account_type !== 'asset' || $custody->asset !== 'BTC'
            || $custody->network !== $transaction->network || $custody->status !== 'active') {
            throw new RuntimeException('BTC ledger accounts are not valid for this payout transaction.');
        }

        return [$user, $custody];
    }

    private function debitJournal(PayoutTransaction $transaction): LedgerTransaction
    {
        $generic = $transaction->legacy_btc_mobile_money_payout_id === null;
        $reference = ($generic ? 'btc-payout:' : 'btc-mobile-money:') . $transaction->reference;
        $journal = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();
        if (! $journal) {
            throw new RuntimeException('The original BTC payout debit journal is missing.');
        }
        [$user, $custody] = $this->ledgerAccounts($transaction);
        $this->assertJournal($journal, $generic ? 'btc_fiat_payout_debit' : 'btc_mobile_money_payout', $transaction, [
            ['account_id' => $user->id, 'direction' => 'debit'],
            ['account_id' => $custody->id, 'direction' => 'credit'],
        ]);
        return $journal;
    }

    private function assertDebitJournal(PayoutTransaction $transaction): void
    {
        $this->debitJournal($transaction);
    }

    private function postRefundJournal(PayoutTransaction $transaction): LedgerTransaction
    {
        [$user, $custody] = $this->ledgerAccounts($transaction);
        $generic = $transaction->legacy_btc_mobile_money_payout_id === null;
        $reference = ($generic ? 'btc-payout-refund:' : 'btc-mobile-money-refund:') . $transaction->reference;
        $journal = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();

        if ($journal) {
            $this->assertJournal($journal, $generic ? 'btc_fiat_payout_refund' : 'btc_mobile_money_refund', $transaction, [
                ['account_id' => $custody->id, 'direction' => 'debit'],
                ['account_id' => $user->id, 'direction' => 'credit'],
            ]);
            return $journal;
        }

        $journal = LedgerTransaction::query()->create([
            'reference' => $reference,
            'type' => $generic ? 'btc_fiat_payout_refund' : 'btc_mobile_money_refund',
            'asset' => 'BTC',
            'network' => $transaction->network,
            'description' => 'Compensating BTC refund after confirmed payout failure.',
            'metadata' => [
                'transfer_reference' => $transaction->reference,
                'original_journal_reference' => ($generic ? 'btc-payout:' : 'btc-mobile-money:') . $transaction->reference,
                'amount_sats' => (int) $transaction->amount_sats,
                'reason' => 'provider_confirmed_failure',
                'payout_rail' => $transaction->payout_rail,
                'country_code' => $transaction->country_code,
                'currency_code' => $transaction->currency_code,
            ],
            'posted_at' => now(),
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $custody->id,
            'direction' => 'debit',
            'amount_sats' => $transaction->amount_sats,
        ]);
        LedgerEntry::query()->create([
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $user->id,
            'direction' => 'credit',
            'amount_sats' => $transaction->amount_sats,
        ]);

        return $journal;
    }

    private function assertJournal(LedgerTransaction $journal, string $type, PayoutTransaction $transaction, array $expected): void
    {
        if ($journal->type !== $type || $journal->asset !== 'BTC'
            || $journal->network !== $transaction->network || $journal->posted_at === null) {
            throw new RuntimeException('An existing payout journal has conflicting header details.');
        }

        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->lockForUpdate()->get();
        if ($entries->count() !== 2) {
            throw new RuntimeException('An existing payout journal is not a complete double-entry posting.');
        }
        foreach ($expected as $line) {
            $matches = $entries->filter(fn (LedgerEntry $entry) =>
                (int) $entry->ledger_account_id === (int) $line['account_id']
                && $entry->direction === $line['direction']
                && (int) $entry->amount_sats === (int) $transaction->amount_sats
            );
            if ($matches->count() !== 1) {
                throw new RuntimeException('An existing payout journal contains incorrect or unbalanced entries.');
            }
        }
    }

    private function recordNotification(PayoutTransaction $canonical, string $type, array $payload): void
    {
        BitcoinNotificationEvent::query()->firstOrCreate(
            ['event_key' => 'btc-payout:' . $type . ':' . $canonical->id],
            [
                'event_type' => $type,
                'user_id' => $canonical->user_id,
                'subject_type' => PayoutTransaction::class,
                'subject_id' => (string) $canonical->id,
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ]
        );
    }
}
