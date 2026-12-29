<?php

namespace App\Middleware\Payments\Collections;

use App\Models\BitcoinCollectionSession;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Services\Ledger\LedgerJournalPoster;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BitcoinCollectionFeeSettlementService
{
    public function __construct(private readonly LedgerJournalPoster $journalPoster) {}

    public function settleIfComplete(BitcoinCollectionSession $session, int $creditedAmountSats): bool
    {
        return DB::transaction(function () use ($session, $creditedAmountSats): bool {
            $session = BitcoinCollectionSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $feeSats = (int) $session->fee_amount_sats;
            if ($session->fee_settled_at !== null || $feeSats < 1) {
                return false;
            }
            if ($creditedAmountSats < (int) $session->total_amount_sats) {
                return false;
            }

            $reference = 'bitcoin-collection-fee:' . $session->uuid;
            $existing = LedgerTransaction::query()
                ->where('reference', $reference)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                $this->assertExistingJournal($existing, $session, $feeSats);
                $session->forceFill(['fee_settled_at' => $existing->posted_at])->save();
                return false;
            }

            $ownerAccountCode = sprintf('BTC:USER:%s:%s', $session->owner_user_id, $session->network);
            $ownerAccount = LedgerAccount::query()->where('code', $ownerAccountCode)->lockForUpdate()->first();
            if (! $ownerAccount || $ownerAccount->account_type !== 'liability'
                || (string) $ownerAccount->user_id !== (string) $session->owner_user_id
                || (int) $ownerAccount->wallet_id !== (int) $session->wallet_id
                || $ownerAccount->asset !== 'BTC' || $ownerAccount->network !== $session->network
                || $ownerAccount->status !== 'active') {
                throw new RuntimeException('The collection owner Bitcoin liability account is unavailable.');
            }

            $revenueCode = 'BTC:REVENUE:COLLECTION_FEES:' . $session->network;
            $revenueAccount = LedgerAccount::query()->firstOrCreate(
                ['code' => $revenueCode],
                [
                    'user_id' => null,
                    'wallet_id' => null,
                    'name' => 'Bitcoin Collection Fee Revenue',
                    'account_type' => 'revenue',
                    'asset' => 'BTC',
                    'network' => $session->network,
                    'status' => 'active',
                ]
            );
            $revenueAccount = LedgerAccount::query()->whereKey($revenueAccount->getKey())->lockForUpdate()->firstOrFail();
            if ($revenueAccount->user_id !== null || $revenueAccount->wallet_id !== null
                || $revenueAccount->account_type !== 'revenue' || $revenueAccount->asset !== 'BTC'
                || $revenueAccount->network !== $session->network || $revenueAccount->status !== 'active') {
                throw new RuntimeException('The Bitcoin collection fee revenue account is invalid.');
            }

            $journal = $this->journalPoster->post([
                'reference' => $reference,
                'type' => 'bitcoin_collection_fee',
                'asset' => 'BTC',
                'network' => $session->network,
                'description' => 'Platform fee deducted from a completed Bitcoin collection.',
                'metadata' => [
                    'collection_session_uuid' => $session->uuid,
                    'owner_user_id' => $session->owner_user_id,
                    'source' => $session->source,
                    'fee_rate_bps' => (int) $session->fee_rate_bps,
                    'fee_amount_sats' => $feeSats,
                    'total_amount_sats' => (int) $session->total_amount_sats,
                ],
                'posted_at' => now(),
            ], [
                ['account' => $ownerAccount, 'direction' => 'debit', 'amount_sats' => $feeSats],
                ['account' => $revenueAccount, 'direction' => 'credit', 'amount_sats' => $feeSats],
            ]);

            $session->forceFill(['fee_settled_at' => $journal->posted_at ?? now()])->save();
            return true;
        }, 3);
    }
    private function assertExistingJournal(LedgerTransaction $journal, BitcoinCollectionSession $session, int $feeSats): void
    {
        $metadata = (array) ($journal->metadata ?? []);
        if ($journal->type !== 'bitcoin_collection_fee'
            || $journal->asset !== 'BTC'
            || $journal->network !== $session->network
            || $journal->posted_at === null
            || ($metadata['collection_session_uuid'] ?? null) !== $session->uuid
            || (string) ($metadata['owner_user_id'] ?? '') !== (string) $session->owner_user_id
            || (int) ($metadata['fee_amount_sats'] ?? 0) !== $feeSats
            || (int) ($metadata['total_amount_sats'] ?? 0) !== (int) $session->total_amount_sats
            || (int) ($metadata['fee_rate_bps'] ?? -1) !== (int) $session->fee_rate_bps
            || ($metadata['source'] ?? null) !== $session->source) {
            throw new RuntimeException('Existing Bitcoin collection fee journal conflicts with the completed collection.');
        }

        $entries = $journal->entries()->with('ledgerAccount')->get();
        if ($entries->count() !== 2) {
            throw new RuntimeException('Existing Bitcoin collection fee journal has an invalid entry count.');
        }

        $expected = [
            [
                'code' => sprintf('BTC:USER:%s:%s', $session->owner_user_id, $session->network),
                'direction' => 'debit',
                'amount_sats' => $feeSats,
                'account_type' => 'liability',
            ],
            [
                'code' => 'BTC:REVENUE:COLLECTION_FEES:' . $session->network,
                'direction' => 'credit',
                'amount_sats' => $feeSats,
                'account_type' => 'revenue',
            ],
        ];

        foreach ($expected as $line) {
            $matches = $entries->filter(function ($entry) use ($line, $journal): bool {
                $account = $entry->ledgerAccount;
                return $account !== null
                    && $account->code === $line['code']
                    && $account->account_type === $line['account_type']
                    && $account->asset === 'BTC'
                    && $account->network === $journal->network
                    && $account->status === 'active'
                    && ($line['account_type'] !== 'liability' || ((string) $account->user_id === (string) $session->owner_user_id && (int) $account->wallet_id === (int) $session->wallet_id))
                    && ($line['account_type'] !== 'revenue' || ($account->user_id === null && $account->wallet_id === null))
                    && $entry->direction === $line['direction']
                    && (int) $entry->amount_sats === $line['amount_sats'];
            });
            if ($matches->count() !== 1) {
                throw new RuntimeException('Existing Bitcoin collection fee journal entries conflict with the completed collection.');
            }
        }
    }

}
