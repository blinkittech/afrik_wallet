<?php

namespace App\Services\Bitcoin;

use App\Models\BtcMobileMoneyPayout;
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

    public function settle(BtcMobileMoneyPayout $transfer, array $providerResult): bool
    {
        return DB::transaction(function () use ($transfer, $providerResult): bool {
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
            $this->assertProviderResult($payout, $providerResult, 'SUCCESSFUL');

            $actualAmount = $this->wholeXafAmount($providerResult['amount'] ?? null);
            if ($actualAmount === null || $actualAmount !== (int) $payout->payout_xaf) {
                $reason = sprintf(
                    'The payout provider reported SUCCESSFUL, but its recipient amount (%s XAF) does not match AFRIK authorized payout (%d XAF). The BTC debit remains posted and reserved. No automatic refund or second payout is allowed.',
                    $actualAmount === null ? 'missing/invalid' : (string) $actualAmount,
                    (int) $payout->payout_xaf
                );

                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    'provider_status' => 'SUCCESSFUL',
                    'provider_checked_at' => now(),
                    'failure_reason' => $reason,
                    'provider_response' => $this->safeResponse($providerResult),
                ])->save();

                $this->activityLogger->log(
                    'bitcoin.mobile_money.provider_success_amount_mismatch',
                    $payout->user,
                    'The payout provider reported a successful Mobile Money payout, but the recipient amount differs from the authorized AFRIK quote. The BTC debit remains posted for reconciliation.',
                    [
                        'transfer_reference' => $payout->reference,
                        'provider_reference' => $payout->provider_reference ?? ($providerResult['reference'] ?? null),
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
                'provider_status' => 'SUCCESSFUL',
                'provider_checked_at' => now(),
                'settled_at' => $payout->settled_at ?? now(),
                'ledger_posted_at' => $journal->posted_at ?? now(),
                'reservation_released_at' => now(),
                'failure_reason' => null,
                'provider_response' => $this->safeResponse($providerResult),
            ])->save();
            app(PayoutLimitReservationService::class)->consume($payout);

            $this->recordPayoutNotification($payout, 'mobile_money_payout_settled', [
                'reference' => $payout->reference,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
                'provider_reference' => $payout->provider_reference,
            ]);
            $this->webhookDispatcher->dispatchMobileMoneyPayoutSettled($payout);

            $this->activityLogger->log(
                'bitcoin.mobile_money.settled',
                $payout->user,
                'The payout provider confirmed the Mobile Money payout. The previously posted BTC debit is finalized.',
                [
                    'transfer_reference' => $payout->reference,
                    'provider_reference' => $payout->provider_reference,
                    'ledger_transaction_id' => $journal->id,
                    'amount_sats' => (int) $payout->amount_sats,
                    'payout_xaf' => (int) $payout->payout_xaf,
                    'operator' => $payout->operator,
                ]
            );

            return true;
        }, 3);
    }

    public function fail(BtcMobileMoneyPayout $transfer, array $providerResult): void
    {
        DB::transaction(function () use ($transfer, $providerResult): void {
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
            $this->assertProviderResult($payout, $providerResult, 'FAILED');

            if ($payout->ledger_posted_at === null) {
                throw new RuntimeException('A payout cannot be finalized as failed until its original BTC debit is posted.');
            }

            // Verify the original debit journal before creating the single
            // compensating refund journal.
            $this->postPayoutDebit($payout);
            $this->postPayoutRefund($payout);

            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                'provider_status' => 'FAILED',
                'provider_checked_at' => now(),
                'reservation_released_at' => now(),
                'failure_reason' => 'The payout provider confirmed that the Mobile Money payout failed. The BTC debit was refunded to the user ledger.',
                'provider_response' => $this->safeResponse($providerResult),
            ])->save();
            app(PayoutLimitReservationService::class)->release($payout, 'Provider confirmed payout failure and BTC refund was posted.');

            $this->recordPayoutNotification($payout, 'mobile_money_payout_failed', [
                'reference' => $payout->reference,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
                'provider_reference' => $payout->provider_reference,
            ]);
            $this->webhookDispatcher->dispatchMobileMoneyPayoutFailed($payout);

            $this->activityLogger->log(
                'bitcoin.mobile_money.failed',
                $payout->user,
                'The payout provider confirmed a failed Mobile Money payout. The BTC debit was refunded through a compensating ledger journal.',
                [
                    'transfer_reference' => $payout->reference,
                    'provider_reference' => $payout->provider_reference,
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


private function assertProviderResult(BtcMobileMoneyPayout $payout, array $result, string $expectedStatus): void
{
    if (isset($result['provider']) && $payout->provider !== null
        && ! hash_equals(strtolower((string) $payout->provider), strtolower((string) $result['provider']))) {
        throw new RuntimeException('Provider response does not match the provider assigned to this payout.');
    }

    if (strtoupper((string) ($result['status'] ?? '')) !== $expectedStatus) {
        throw new RuntimeException(
            'Only a confirmed ' . $expectedStatus . ' provider payout can be finalized.'
        );
    }

    if (strtoupper((string) ($result['currency'] ?? '')) !== 'XAF') {
        throw new RuntimeException('Provider response did not confirm the quoted XAF currency.');
    }

    // Provider application/fee amounts may differ from the recipient amount.
    // Do not compare gross amounts here. settle() separately verifies the
    // actual recipient amount for successful payouts.
    if ($expectedStatus === 'FAILED') {
        // Failed payouts may not contain a meaningful recipient amount.
    }

    if (
        ! isset($result['external_reference'])
        || ! hash_equals($payout->reference, (string) $result['external_reference'])
    ) {
        throw new RuntimeException(
            'Provider external reference does not match the AFRIK transfer.'
        );
    }

    if (
        isset($result['reference'])
        && $payout->provider_reference !== null
        && ! hash_equals(
            (string) $payout->provider_reference,
            (string) $result['reference']
        )
    ) {
        throw new RuntimeException(
            'Provider reference does not match the initiated payout.'
        );
    }

    if (
        isset($result['to'])
        && ! hash_equals($payout->recipient_phone, (string) $result['to'])
    ) {
        throw new RuntimeException(
            'Provider recipient does not match the authorized mobile number.'
        );
    }

    if (
        isset($result['operator'])
        && strtoupper((string) $result['operator']) !== strtoupper($payout->operator)
    ) {
        throw new RuntimeException(
            'Provider operator does not match the selected mobile network.'
        );
    }
}


    private function wholeXafAmount(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $amount = trim((string) $value);
        if (! preg_match('/^\d+(?:\.0+)?$/', $amount)) {
            return null;
        }

        return (int) $amount;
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
            'description' => ($payout->wallet_source === 'lightning' ? 'Lightning BTC' : 'On-chain BTC') . ' debited before fiat provider dispatch.',
            'metadata' => [
                'transfer_reference' => $payout->reference,
                'provider' => (string) ($payout->provider ?? config('services.fiat_payouts.default_provider', 'unknown')),
                'provider_reference' => $payout->provider_reference,
                'operator' => $payout->operator,
                'wallet_source' => $payout->wallet_source,
                'funding_source' => $payout->funding_source,
                'recipient_phone' => $payout->recipient_phone,
                'amount_sats' => (int) $payout->amount_sats,
                'payout_xaf' => (int) $payout->payout_xaf,
                'gross_xaf' => (int) $payout->gross_xaf,
                'provider_fee_xaf' => (int) $payout->provider_fee_xaf,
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
                'description' => 'Compensating BTC refund after confirmed fiat provider failure.',
                'metadata' => [
                    'transfer_reference' => $payout->reference,
                    'original_journal_reference' => 'btc-mobile-money:' . $payout->reference,
                    'provider_reference' => $payout->provider_reference,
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

    private function safeResponse(array $response): array
    {
        $sensitive = ['token', 'access_token', 'refresh_token', 'password', 'authorization', 'signature', 'secret', 'api_key'];
        $sanitized = [];
        foreach ($response as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                continue;
            }
            $sanitized[$key] = is_array($value) ? $this->safeResponse($value) : $value;
        }
        return $sanitized;
    }
}
