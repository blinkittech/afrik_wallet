<?php

namespace App\Services\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Core\Payments\ValueObjects\PayoutExecutionStatus;
use App\Middleware\Compliance\Limits\PayoutLimitReservationService;
use App\Models\BitcoinNotificationEvent;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Services\Activity\ActivityLogger;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BtcMobileMoneySettlementService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly DeveloperWebhookEventDispatcher $webhookDispatcher,
    ) {}

    /**
     * Debit the user's BTC liability before the fiat provider request is sent.
     * Must be called in the same transaction that moves the payout into its
     * processing state. The unique journal reference makes retries idempotent.
     */
    public function debitForDispatch(BtcMobileMoneyPayout $transfer): bool
    {
        return DB::transaction(function () use ($transfer): bool {
            $payout = BtcMobileMoneyPayout::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($payout->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
                || $payout->reserved_at === null
                || $payout->reservation_released_at !== null
                || ! $this->hasVerifiedFunding($payout)) {
                throw new RuntimeException('BTC Mobile Money funding is not authorized and verified for debit.');
            }

            $alreadyDebited = $payout->ledger_posted_at !== null;
            $journal = $this->postPayoutDebit($payout);
            $payout->forceFill(['ledger_posted_at' => $journal->posted_at ?? now()])->save();

            if (! $alreadyDebited) {
                $this->activityLogger->log(
                    'bitcoin.mobile_money.debited',
                    $payout->user,
                    'BTC was debited from the user ledger before the fiat payout request was dispatched.',
                    [
                        'transfer_reference' => $payout->reference,
                    'ledger_transaction_id' => $journal->id,
                        'wallet_source' => $payout->wallet_source,
                        'funding_source' => $payout->funding_source,
                        'amount_sats' => (int) $payout->amount_sats,
                        'payout_xaf' => (int) $payout->payout_xaf,
                    ]
                );
            }

            return true;
        }, 3);
    }

    public function settle(BtcMobileMoneyPayout $transfer, PayoutExecutionOutcome $outcome): bool
    {
        return DB::transaction(function () use ($transfer, $outcome): bool {
            $payout = BtcMobileMoneyPayout::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($payout->status === BtcMobileMoneyPayout::STATUS_SETTLED) {
                return false;
            }
            if ($payout->status === BtcMobileMoneyPayout::STATUS_FAILED
                || $payout->reservation_released_at !== null
                || ! in_array($payout->status, [
                    BtcMobileMoneyPayout::STATUS_PROCESSING,
                    BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                    BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                ], true)) {
                throw new RuntimeException('A failed, released or unsubmitted payout cannot be settled.');
            }

            $this->assertPayoutSource($payout);
            $this->assertOutcome($payout, $outcome, PayoutExecutionStatus::SUCCESSFUL);

            $actualAmount = $outcome->recipientAmount;
            if ($actualAmount === null || $actualAmount !== (int) $payout->payout_xaf) {
                $reason = sprintf(
                    'The execution system reported success, but its recipient amount (%s XAF) does not match AFRIK authorized payout (%d XAF). The BTC debit remains posted and reserved. No automatic refund or second payout is allowed.',
                    $actualAmount === null ? 'missing/invalid' : (string) $actualAmount,
                    (int) $payout->payout_xaf
                );

                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    'failure_reason' => $reason,
                ])->save();

                $this->activityLogger->log(
                    'bitcoin.mobile_money.provider_success_amount_mismatch',
                    $payout->user,
                    'The execution system reported a successful Mobile Money payout, but the recipient amount differs from the authorized AFRIK quote. The BTC debit remains posted for reconciliation.',
                    [
                        'transfer_reference' => $payout->reference,
                        'expected_payout_xaf' => (int) $payout->payout_xaf,
                        'reported_amount_xaf' => $actualAmount,
                        'gross_xaf' => (int) $payout->gross_xaf,
                    ]
                );

                return false;
            }

            // Backward-compatible recovery for a payout initiated before the
            // immediate-debit release. New submissions are debited pre-dispatch.
            $journal = $this->postPayoutDebit($payout);
            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_SETTLED,
                'settled_at' => $payout->settled_at ?? now(),
                'ledger_posted_at' => $journal->posted_at ?? now(),
                'reservation_released_at' => now(),
                'failure_reason' => null,
            ])->save();
            app(PayoutLimitReservationService::class)->consume($payout);
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->consume('btc_fiat_payout', $payout->reference);

            $this->recordPayoutNotification($payout, 'mobile_money_payout_settled', [
                'reference' => $payout->reference,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
            ]);
            $this->webhookDispatcher->dispatchMobileMoneyPayoutSettled($payout);

            $this->activityLogger->log(
                'bitcoin.mobile_money.settled',
                $payout->user,
                'The execution system confirmed the Mobile Money payout. The previously posted BTC debit is finalized.',
                [
                    'transfer_reference' => $payout->reference,
                    'ledger_transaction_id' => $journal->id,
                    'amount_sats' => (int) $payout->amount_sats,
                    'payout_xaf' => (int) $payout->payout_xaf,
                    'operator' => $payout->operator,
                ]
            );

            return true;
        }, 3);
    }

    public function fail(BtcMobileMoneyPayout $transfer, PayoutExecutionOutcome $outcome): void
    {
        DB::transaction(function () use ($transfer, $outcome): void {
            $payout = BtcMobileMoneyPayout::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($payout->status === BtcMobileMoneyPayout::STATUS_SETTLED) {
                throw new RuntimeException('A settled transfer cannot be marked failed.');
            }
            if ($payout->status === BtcMobileMoneyPayout::STATUS_FAILED
                && $payout->reservation_released_at !== null) {
                return;
            }
            if (! in_array($payout->status, [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ], true)) {
                throw new RuntimeException('Only a submitted payout can be marked failed.');
            }

            $this->assertPayoutSource($payout);
            $this->assertOutcome($payout, $outcome, PayoutExecutionStatus::FAILED);

            if ($payout->ledger_posted_at === null) {
                throw new RuntimeException('A payout cannot be finalized as failed until its original BTC debit is posted.');
            }

            // Verify the original debit journal before creating the single
            // compensating refund journal.
            $this->postPayoutDebit($payout);
            $this->postPayoutRefund($payout);

            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                'reservation_released_at' => now(),
                'failure_reason' => 'The execution system confirmed that the Mobile Money payout failed. The BTC debit was refunded to the user ledger.',
            ])->save();
            app(PayoutLimitReservationService::class)->release($payout, 'Confirmed payout failure and BTC refund were posted.');
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('btc_fiat_payout', $payout->reference, 'Provider confirmed failure and BTC refund was posted.');

            $this->recordPayoutNotification($payout, 'mobile_money_payout_failed', [
                'reference' => $payout->reference,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
            ]);
            $this->webhookDispatcher->dispatchMobileMoneyPayoutFailed($payout);

            $this->activityLogger->log(
                'bitcoin.mobile_money.failed',
                $payout->user,
                'The execution system confirmed a failed Mobile Money payout. The BTC debit was refunded through a compensating ledger journal.',
                [
                    'transfer_reference' => $payout->reference,
                    'refunded_at' => $payout->refunded_at?->toIso8601String(),
                ]
            );
        }, 3);
    }

    private function hasVerifiedFunding(BtcMobileMoneyPayout $payout): bool
    {
        if ($payout->funding_source === 'internal') {
            return $payout->authorized_at !== null;
        }

        if ($payout->wallet_source === 'onchain') {
            return $payout->payment_bitcoin_transaction_id !== null
                && $payout->payment_credited_at !== null
                && (int) $payout->received_amount_sats === (int) $payout->amount_sats
                && $payout->funding_status === 'exact_amount_credited';
        }

        return $payout->wallet_source === 'lightning'
            && $payout->lightning_payment_hash !== null
            && $payout->lightning_invoice_state === 'SETTLED'
            && $payout->lightning_settled_at !== null
            && $payout->payment_credited_at !== null
            && (int) $payout->received_amount_sats === (int) $payout->amount_sats
            && (int) $payout->lightning_amount_msat === (int) $payout->amount_sats * 1000;
    }

    private function assertPayoutSource(BtcMobileMoneyPayout $payout): void
    {
        if (! in_array($payout->wallet_source, ['onchain', 'lightning'], true)
            || ! in_array($payout->funding_source, ['internal', 'external'], true)) {
            throw new RuntimeException('BTC Mobile Money payout has an invalid wallet or funding source.');
        }
    }


private function assertOutcome(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome, PayoutExecutionStatus $expectedStatus): void
{
    if ($outcome->status !== $expectedStatus) {
        throw new RuntimeException('The payout execution outcome is not in the required final state.');
    }
    if (! hash_equals((string) $payout->reference, $outcome->payoutReference)) {
        throw new RuntimeException('Payout execution outcome does not match the authorized transfer.');
    }
    if (strtoupper($outcome->currency) !== 'XAF') {
        throw new RuntimeException('Payout execution outcome currency does not match the authorized quote.');
    }
    if ($outcome->recipientPhone !== null
        && ! hash_equals((string) $payout->recipient_phone, $outcome->recipientPhone)) {
        throw new RuntimeException('Payout execution outcome recipient does not match the authorized mobile number.');
    }
    if ($outcome->operator !== null
        && strtoupper($outcome->operator) !== strtoupper((string) $payout->operator)) {
        throw new RuntimeException('Payout execution outcome operator does not match the selected mobile network.');
    }
}



    private function ledgerAccounts(BtcMobileMoneyPayout $payout): array
    {
        $userCode = sprintf('BTC:USER:%s:%s', $payout->user_id, $payout->network);
        $custodyCode = $payout->wallet_source === 'lightning'
            ? 'BTC:LIGHTNING:CUSTODY:' . $payout->network
            : 'BTC:CUSTODY:' . $payout->network;
        $user = LedgerAccount::query()->where('code', $userCode)->lockForUpdate()->first();
        $custody = LedgerAccount::query()->where('code', $custodyCode)->lockForUpdate()->first();

        if (! $user || ! $custody
            || (string) $user->user_id !== (string) $payout->user_id
            || (int) $user->wallet_id !== (int) $payout->wallet_id
            || $user->account_type !== 'liability' || $user->asset !== 'BTC'
            || $user->network !== $payout->network || $user->status !== 'active'
            || $custody->account_type !== 'asset' || $custody->asset !== 'BTC'
            || $custody->network !== $payout->network || $custody->status !== 'active') {
            throw new RuntimeException('BTC ledger accounts are not valid for this Mobile Money payout.');
        }

        return [$user, $custody];
    }

    private function postPayoutDebit(BtcMobileMoneyPayout $payout): LedgerTransaction
    {
        if ((int) $payout->amount_sats <= 0 || ! $this->hasVerifiedFunding($payout)) {
            throw new RuntimeException('BTC Mobile Money funding is not independently verified for ledger debit.');
        }

        [$user, $custody] = $this->ledgerAccounts($payout);
        $reference = 'btc-mobile-money:' . $payout->reference;
        $journal = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();

        if ($journal) {
            $this->assertJournal($journal, 'btc_mobile_money_payout', $payout, [
                ['account_id' => $user->id, 'direction' => 'debit'],
                ['account_id' => $custody->id, 'direction' => 'credit'],
            ]);
            return $journal;
        }

        $journal = LedgerTransaction::create([
            'reference' => $reference,
            'type' => 'btc_mobile_money_payout',
            'asset' => 'BTC',
            'network' => $payout->network,
            'description' => ($payout->wallet_source === 'lightning' ? 'Lightning BTC' : 'On-chain BTC') . ' debited before external payout execution.',
            'metadata' => [
                'transfer_reference' => $payout->reference,
                'operator' => $payout->operator,
                'wallet_source' => $payout->wallet_source,
                'funding_source' => $payout->funding_source,
                'recipient_phone' => $payout->recipient_phone,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
                'gross_xaf' => (int) $payout->gross_xaf,
                'execution_fee_xaf' => (int) $payout->provider_fee_xaf,
                'platform_fee_xaf' => (int) $payout->platform_fee_xaf,
                'debited_before_provider_dispatch' => true,
            ],
            'posted_at' => now(),
        ]);

        LedgerEntry::create([
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $user->id,
            'direction' => 'debit',
            'amount_sats' => $payout->amount_sats,
        ]);
        LedgerEntry::create([
            'ledger_transaction_id' => $journal->id,
            'ledger_account_id' => $custody->id,
            'direction' => 'credit',
            'amount_sats' => $payout->amount_sats,
        ]);

        return $journal;
    }

    private function postPayoutRefund(BtcMobileMoneyPayout $payout): LedgerTransaction
    {
        [$user, $custody] = $this->ledgerAccounts($payout);
        $reference = 'btc-mobile-money-refund:' . $payout->reference;
        $journal = LedgerTransaction::query()->where('reference', $reference)->lockForUpdate()->first();

        if ($journal) {
            $this->assertJournal($journal, 'btc_mobile_money_refund', $payout, [
                ['account_id' => $custody->id, 'direction' => 'debit'],
                ['account_id' => $user->id, 'direction' => 'credit'],
            ]);
        } else {
            $journal = LedgerTransaction::create([
                'reference' => $reference,
                'type' => 'btc_mobile_money_refund',
                'asset' => 'BTC',
                'network' => $payout->network,
                'description' => 'Compensating BTC refund after confirmed payout failure.',
                'metadata' => [
                    'transfer_reference' => $payout->reference,
                    'original_journal_reference' => 'btc-mobile-money:' . $payout->reference,
                        'amount_sats' => (int) $payout->amount_sats,
                    'reason' => 'provider_confirmed_failure',
                ],
                'posted_at' => now(),
            ]);
            LedgerEntry::create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $custody->id,
                'direction' => 'debit',
                'amount_sats' => $payout->amount_sats,
            ]);
            LedgerEntry::create([
                'ledger_transaction_id' => $journal->id,
                'ledger_account_id' => $user->id,
                'direction' => 'credit',
                'amount_sats' => $payout->amount_sats,
            ]);
        }

        $payout->forceFill(['refunded_at' => $payout->refunded_at ?? ($journal->posted_at ?? now())])->save();
        return $journal;
    }

    private function assertJournal(LedgerTransaction $journal, string $type, BtcMobileMoneyPayout $payout, array $expected): void
    {
        if ($journal->type !== $type || $journal->asset !== 'BTC'
            || $journal->network !== $payout->network || $journal->posted_at === null) {
            throw new RuntimeException('An existing BTC Mobile Money journal has conflicting header details.');
        }

        $entries = LedgerEntry::query()->where('ledger_transaction_id', $journal->id)->lockForUpdate()->get();
        if ($entries->count() !== 2) {
            throw new RuntimeException('An existing BTC Mobile Money journal is not a complete double-entry posting.');
        }
        foreach ($expected as $line) {
            $matches = $entries->filter(fn (LedgerEntry $entry) =>
                (int) $entry->ledger_account_id === (int) $line['account_id']
                && $entry->direction === $line['direction']
                && (int) $entry->amount_sats === (int) $payout->amount_sats
            );
            if ($matches->count() !== 1) {
                throw new RuntimeException('An existing BTC Mobile Money journal contains incorrect or unbalanced entries.');
            }
        }
    }

    private function recordPayoutNotification(BtcMobileMoneyPayout $payout, string $type, array $payload): void
    {
        BitcoinNotificationEvent::query()->firstOrCreate(
            ['event_key' => 'btc-mobile-money:' . $type . ':' . $payout->id],
            [
                'event_type' => $type,
                'user_id' => $payout->user_id,
                'subject_type' => BtcMobileMoneyPayout::class,
                'subject_id' => (string) $payout->id,
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ]
        );
    }
}
