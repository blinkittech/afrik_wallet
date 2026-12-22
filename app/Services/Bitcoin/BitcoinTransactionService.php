<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;

use App\Models\BitcoinScanState;
use App\Models\BitcoinTransaction;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BitcoinTransactionService
{
    public function __construct(
        private readonly BitcoinNode $bitcoin,
        private readonly LedgerService $ledger,
        private readonly ActivityLogger $activityLogger,
        private readonly BtcMobileMoneyExternalFundingService $externalFunding
    ) {}

    /**
     * Scan Bitcoin Core for incoming user deposits.
     */
    public function scanDeposits(?string $network = null): array
    {
        $explicitNetwork = $network !== null;
        $network = $network ?: (string) config('bitcoin.network');

        if (!in_array($network, ['testnet4', 'main'], true)
            || ($explicitNetwork && ! (bool) config('bitcoin.networks.' . $network . '.enabled', false))) {
            throw new RuntimeException('Unsupported or disabled Bitcoin network profile.');
        }

        $blockchain = $this->bitcoin->getBlockchainInfo();

        if (($blockchain['chain'] ?? null) !== $network) {
            throw new RuntimeException(
                'Bitcoin Core network does not match AFRIK configuration.'
            );
        }

        $state = BitcoinScanState::firstOrCreate(
            ['network' => $network]
        );

        $requiredConfirmations = max(
            1,
            (int) config('bitcoin.deposit_confirmations', 1)
        );

        /*
         * Keep a small confirmation overlap so transactions remain visible
         * while they approach the crediting threshold.
         */
        $targetConfirmations = $requiredConfirmations + 1;

        try {
            $result = $this->bitcoin->call(
                'listsinceblock',
                [
                    $state->last_block_hash,
                    $targetConfirmations,
                    false,
                    true,
                ],
                true
            );

            if (!is_array($result)) {
                throw new RuntimeException(
                    'Bitcoin Core returned an invalid deposit scan response.'
                );
            }

            $detected = 0;
            $updated = 0;
            $credited = 0;
            $orphaned = 0;

            foreach (($result['transactions'] ?? []) as $entry) {
                if (($entry['category'] ?? null) !== 'receive') {
                    continue;
                }

                $outcome = $this->processReceivedOutput(
                    $entry,
                    $network,
                    $requiredConfirmations
                );

                if ($outcome === 'detected') {
                    $detected++;
                } elseif ($outcome === 'updated') {
                    $updated++;
                } elseif ($outcome === 'credited') {
                    $credited++;
                }
            }

            foreach (($result['removed'] ?? []) as $entry) {
                if (($entry['category'] ?? null) !== 'receive') {
                    continue;
                }

                if ($this->processRemovedOutput($entry, $network)) {
                    $orphaned++;
                }
            }


            /*
             * Refresh existing uncredited deposits directly from the wallet.
             * This catches mempool transactions that are not repeated by the
             * incremental listsinceblock response.
             */
            $refreshed = $this->refreshPendingDeposits(
                $network,
                $requiredConfirmations
            );

            $detected += $refreshed['detected'];
            $updated += $refreshed['updated'];
            $credited += $refreshed['credited'];
            $orphaned += $refreshed['orphaned'];

            /*
             * Only advance the cursor after all returned entries have
             * been processed successfully.
             */
            $lastBlock = $result['lastblock'] ?? null;

            $state->update([
                'last_block_hash' => is_string($lastBlock)
                    ? $lastBlock
                    : $state->last_block_hash,

                'last_block_height' => $blockchain['blocks'] ?? null,
                'last_scanned_at' => now(),
                'last_error' => null,
            ]);

            return [
                'network' => $network,
                'detected' => $detected,
                'updated' => $updated,
                'credited' => $credited,
                'orphaned' => $orphaned,
                'block_height' => $blockchain['blocks'] ?? null,
            ];

        } catch (Throwable $exception) {
            $state->update([
                'last_error' => substr($exception->getMessage(), 0, 5000),
            ]);

            throw $exception;
        }
    }


    /**
     * Refresh deposits already detected by AFRIK.
     *
     * listsinceblock is incremental. A transaction can remain in the mempool
     * without being returned on every subsequent scan, so pending user
     * deposits must also be checked directly through the wallet RPC.
     */
    private function refreshPendingDeposits(
        string $network,
        int $requiredConfirmations
    ): array {
        $totals = [
            'detected' => 0,
            'updated' => 0,
            'credited' => 0,
            'orphaned' => 0,
        ];

        BitcoinTransaction::query()
            ->with('walletAddress')
            ->where('network', $network)
            ->whereNull('credited_at')
            ->whereIn('status', ['detected', 'confirming', 'confirmed'])
            ->orderBy('id')
            ->chunkById(100, function ($deposits) use (
                $network,
                $requiredConfirmations,
                &$totals
            ) {
                foreach ($deposits as $deposit) {
                    if (!$deposit->walletAddress) {
                        continue;
                    }

                    $transaction = $this->bitcoin->call(
                        'gettransaction',
                        [$deposit->txid, true],
                        true
                    );

                    if (!is_array($transaction)) {
                        throw new RuntimeException(
                            'Bitcoin Core returned an invalid transaction refresh response.'
                        );
                    }

                    $confirmations = (int) ($transaction['confirmations'] ?? 0);

                    $details = $transaction['details'] ?? [];
                    $matchingDetail = null;

                    foreach ($details as $detail) {
                        if (
                            ($detail['category'] ?? null) === 'receive'
                            && (int) ($detail['vout'] ?? -1) === (int) $deposit->vout
                            && ($detail['address'] ?? null) === $deposit->walletAddress->address
                        ) {
                            $matchingDetail = $detail;
                            break;
                        }
                    }

                    if (!$matchingDetail) {
                        continue;
                    }

                    $isAbandoned = (bool) (
                        $transaction['abandoned']
                        ?? $matchingDetail['abandoned']
                        ?? false
                    );

                    $hasConflicts = !empty($transaction['walletconflicts']);

                    /*
                     * Negative confirmations indicate a conflicted transaction.
                     * Abandoned or conflicted deposits must not be credited.
                     */
                    if ($confirmations < 0 || $isAbandoned || $hasConflicts) {
                        if ($this->processRemovedOutput([
                            'txid' => $deposit->txid,
                            'vout' => $deposit->vout,
                        ], $network)) {
                            $totals['orphaned']++;
                        }

                        continue;
                    }

                    $entry = [
                        'category' => 'receive',
                        'txid' => $deposit->txid,
                        'vout' => $deposit->vout,
                        'address' => $deposit->walletAddress->address,
                        'amount' => $matchingDetail['amount'] ?? null,
                        'confirmations' => max(0, $confirmations),
                        'blockhash' => $transaction['blockhash'] ?? null,
                        'blockheight' => $transaction['blockheight'] ?? null,
                    ];

                    $outcome = $this->processReceivedOutput(
                        $entry,
                        $network,
                        $requiredConfirmations
                    );

                    if (isset($totals[$outcome])) {
                        $totals[$outcome]++;
                    }
                }
            });

        return $totals;
    }

    /**
     * Process one incoming Bitcoin output.
     */
    private function processReceivedOutput(
        array $entry,
        string $network,
        int $requiredConfirmations
    ): string {
        $txid = $entry['txid'] ?? null;
        $vout = $entry['vout'] ?? null;
        $address = $entry['address'] ?? null;

        if (
            !is_string($txid)
            || !preg_match('/^[a-fA-F0-9]{64}$/', $txid)
            || !is_numeric($vout)
            || !is_string($address)
        ) {
            return 'ignored';
        }

        $amountSats = $this->convertBtcToSatoshis(
            $entry['amount'] ?? null
        );

        if ($amountSats <= 0) {
            return 'ignored';
        }

        $walletAddress = WalletAddress::query()
            ->where('address', $address)
            ->where('network', $network)
            ->whereHas('wallet', function ($query) {
                $query->where('asset', 'BTC')
                    ->where('status', 'active');
            })
            ->with('wallet')
            ->first();

        /*
         * Ignore payments that do not belong to an AFRIK user address.
         */
        if (!$walletAddress || !$walletAddress->wallet) {
            return 'ignored';
        }

        $confirmations = max(
            0,
            (int) ($entry['confirmations'] ?? 0)
        );

        $blockHash = $entry['blockhash'] ?? null;
        $blockHeight = $entry['blockheight'] ?? null;

        $outcome = DB::transaction(function () use (
            $entry,
            $network,
            $txid,
            $vout,
            $amountSats,
            $walletAddress,
            $confirmations,
            $blockHash,
            $blockHeight,
            $requiredConfirmations
        ) {
            $deposit = BitcoinTransaction::query()
                ->where('network', $network)
                ->where('txid', $txid)
                ->where('vout', (int) $vout)
                ->lockForUpdate()
                ->first();

            $isNew = !$deposit;

            if (!$deposit) {
                $deposit = new BitcoinTransaction([
                    'network' => $network,
                    'txid' => $txid,
                    'vout' => (int) $vout,
                    'wallet_id' => $walletAddress->wallet_id,
                    'wallet_address_id' => $walletAddress->id,
                    'user_id' => $walletAddress->wallet->user_id,
                    'amount_sats' => $amountSats,
                    'detected_at' => now(),
                ]);
            }

            /*
             * An already credited output is never silently downgraded
             * by an ordinary scan result.
             */
            if ($deposit->credited_at !== null) {
                if ($confirmations > $deposit->confirmations) {
                    $deposit->update([
                        'confirmations' => $confirmations,
                        'block_hash' => $blockHash,
                        'block_height' => $blockHeight,
                        'last_seen_at' => now(),
                    ]);
                }

                return 'ignored';
            }

            $previousConfirmations = (int) $deposit->confirmations;
            $previousStatus = $deposit->status;

            $status = 'detected';

            if ($confirmations > 0) {
                $status = 'confirming';
            }

            if ($confirmations >= $requiredConfirmations) {
                $status = 'confirmed';
            }

            $deposit->fill([
                'amount_sats' => $amountSats,
                'confirmations' => $confirmations,
                'block_hash' => $blockHash,
                'block_height' => $blockHeight,
                'status' => $status,
                'last_seen_at' => now(),
                'confirmed_at' => $status === 'confirmed'
                    ? ($deposit->confirmed_at ?? now())
                    : null,
            ]);

            $deposit->save();

            $walletAddress->update([
                'is_used' => true,
                'first_seen_at' => $walletAddress->first_seen_at ?? now(),
                'last_seen_at' => now(),
            ]);

            if ($isNew) {
                $this->activityLogger->log(
                    'bitcoin.deposit.detected',
                    $walletAddress->wallet->user,
                    'Incoming Bitcoin deposit detected.',
                    [
                        'bitcoin_transaction_id' => $deposit->id,
                        'txid' => $txid,
                        'vout' => (int) $vout,
                        'amount_sats' => $amountSats,
                        'network' => $network,
                        'confirmations' => $confirmations,
                    ]
                );

                return 'detected';
            }

            if (
                $previousConfirmations !== $confirmations
                || $previousStatus !== $status
            ) {
                $this->activityLogger->log(
                    'bitcoin.deposit.confirmations_updated',
                    $walletAddress->wallet->user,
                    'Bitcoin deposit confirmation status updated.',
                    [
                        'bitcoin_transaction_id' => $deposit->id,
                        'txid' => $txid,
                        'vout' => (int) $vout,
                        'previous_confirmations' => $previousConfirmations,
                        'confirmations' => $confirmations,
                        'status' => $status,
                        'network' => $network,
                    ]
                );

                return 'updated';
            }

            return 'ignored';
        }, 3);

        /*
         * Credit outside the detection transaction.
         * LedgerService has its own database transaction and idempotency.
         */
        $deposit = BitcoinTransaction::query()
            ->where('network', $network)
            ->where('txid', $txid)
            ->where('vout', (int) $vout)
            ->firstOrFail();

        if ($confirmations >= $requiredConfirmations && $deposit->credited_at === null) {
            $wasCredited = $this->ledger->creditBitcoinDeposit($deposit);
            $deposit->refresh();
            if ($wasCredited || $deposit->credited_at !== null) {
                $outcome = 'credited';
            }
        }

        $deposit->refresh();

        // Synchronize developer payment requests only after the deposit row
        // exists and its latest ledger state has been committed. This also
        // records pending incoming payments before their confirmation threshold.
        app(
            \App\Services\Developer\DeveloperPaymentRequestLifecycleService::class
        )->syncForDeposit($deposit);

        // This is deliberately after LedgerService has returned (its DB
        // transaction has committed). The external funding service checks
        // credited_at and the exact satoshi amount before it can submit.
        if ($deposit->credited_at !== null) {
            $this->externalFunding->processConfirmedDeposit($deposit);
        }

        return $outcome;
    }

    /**
     * Handle an output removed from the active wallet transaction history.
     *
     * Credited deposits are flagged for review, not automatically reversed.
     */
    private function processRemovedOutput(
        array $entry,
        string $network
    ): bool {
        $txid = $entry['txid'] ?? null;
        $vout = $entry['vout'] ?? null;

        if (
            !is_string($txid)
            || !is_numeric($vout)
        ) {
            return false;
        }

        return DB::transaction(function () use (
            $txid,
            $vout,
            $network
        ) {
            $deposit = BitcoinTransaction::query()
                ->where('network', $network)
                ->where('txid', $txid)
                ->where('vout', (int) $vout)
                ->lockForUpdate()
                ->first();

            if (!$deposit) {
                return false;
            }

            $status = $deposit->credited_at !== null
                ? 'reorg_review'
                : 'orphaned';

            $deposit->update([
                'confirmations' => 0,
                'block_hash' => null,
                'block_height' => null,
                'status' => $status,
            ]);

            /*
            * A previously credited deposit removed from the chain
            * requires payment request review as well.
            */
            app(
                \App\Services\Developer\DeveloperPaymentRequestLifecycleService::class
            )->syncForDeposit($deposit->fresh());

            $this->activityLogger->log(
                'bitcoin.deposit.removed_from_chain',
                $deposit->user,
                $deposit->credited_at !== null
                    ? 'Previously credited Bitcoin deposit requires reorganisation review.'
                    : 'Bitcoin deposit was removed from the active chain.',
                [
                    'bitcoin_transaction_id' => $deposit->id,
                    'txid' => $deposit->txid,
                    'vout' => $deposit->vout,
                    'amount_sats' => $deposit->amount_sats,
                    'network' => $network,
                    'previously_credited' => $deposit->credited_at !== null,
                    'status' => $status,
                ]
            );

            return true;
        }, 3);
    }

    /**
     * Convert a Bitcoin decimal amount to integer satoshis.
     */
    private function convertBtcToSatoshis(mixed $amount): int
    {
        if (!is_numeric($amount)) {
            throw new RuntimeException(
                'Bitcoin Core returned an invalid BTC amount.'
            );
        }

        /*
         * Bitcoin Core returns BTC amounts with at most eight decimal places.
         * Convert the formatted decimal components directly to integer sats.
         * This avoids a runtime dependency on the optional BCMath extension.
         */
        $btcValue = (float) $amount;
        if (!is_finite($btcValue) || $btcValue <= 0) {
            return 0;
        }

        $btc = number_format($btcValue, 8, '.', '');
        [$wholeBtc, $fractionalBtc] = explode('.', $btc, 2);

        $wholeSats = (int) $wholeBtc * 100_000_000;
        $fractionalSats = (int) str_pad($fractionalBtc, 8, '0');

        return $wholeSats + $fractionalSats;
    }
}
