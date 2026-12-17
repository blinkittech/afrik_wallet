<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use RuntimeException;

/**
 * Builds, signs, finalizes and verifies a Bitcoin payout transaction.
 *
 * This service is deliberately limited to transaction construction. It does
 * not persist payout state, submit broadcasts, settle the ledger, or release
 * reservations. Those decisions remain with BitcoinPayoutExecutionService.
 */
class BitcoinPayoutTransactionBuilder
{
    public function __construct(
        private readonly BitcoinNode $rpc,
        private readonly BitcoinFinalizedTransactionVerifier $verifier
    ) {
    }

    /**
     * @return array{hex: string, txid: string, fee_sats: int}
     */
    public function build(BitcoinPayout $payout): array
    {
        $addressCheck = $this->rpc->call(
            'validateaddress',
            [$payout->recipient_address],
            true
        );

        if (! is_array($addressCheck) || ($addressCheck['isvalid'] ?? null) !== true) {
            throw new RuntimeException('The recipient address is invalid.');
        }

        $amountSats = (int) $payout->amount_sats;
        if ($amountSats <= 0) {
            throw new RuntimeException('The Bitcoin payout amount is invalid.');
        }

        $amountBtc = (float) $this->verifier->satoshisToBtc($amountSats);
        if (! is_finite($amountBtc) || $amountBtc <= 0) {
            throw new RuntimeException('The Bitcoin payout amount is invalid.');
        }

        // Bitcoin Core's fee_rate option expects sat/vB.
        $feeRateSatPerVbyte = (float) $payout->fee_rate_sat_vbyte;
        if (! is_finite($feeRateSatPerVbyte) || $feeRateSatPerVbyte <= 0) {
            throw new RuntimeException('The approved Bitcoin fee rate is invalid.');
        }

        $created = $this->rpc->call(
            'walletcreatefundedpsbt',
            [
                [],
                [$payout->recipient_address => $amountBtc],
                0,
                [
                    'add_inputs' => true,
                    'lockUnspents' => false,
                    'fee_rate' => $feeRateSatPerVbyte,
                ],
                true,
            ],
            true
        );

        if (! is_array($created) || ! is_string($created['psbt'] ?? null)
            || $created['psbt'] === '' || ! array_key_exists('fee', $created)) {
            throw new RuntimeException('Bitcoin Core did not return a valid funded PSBT.');
        }

        $actualFeeSats = $this->verifier->btcAmountToSatoshis($created['fee']);
        if ($actualFeeSats < 0) {
            throw new RuntimeException('Bitcoin Core returned an invalid fee.');
        }

        $maximumFee = max(0, (int) config('bitcoin.payouts.max_fee_sats', 50000));
        if ($actualFeeSats > $maximumFee) {
            throw new RuntimeException('The network fee exceeds the configured maximum payout fee.');
        }

        // Never charge more than the fee approved by the user.
        if ($actualFeeSats > (int) $payout->fee_sats) {
            throw new RuntimeException('The actual network fee exceeds the approved payout fee.');
        }

        $processed = $this->rpc->call(
            'walletprocesspsbt',
            [$created['psbt'], true, 'ALL', true],
            true
        );

        if (! is_array($processed) || ! is_string($processed['psbt'] ?? null)
            || $processed['psbt'] === '' || ($processed['complete'] ?? null) !== true) {
            throw new RuntimeException('The configured Bitcoin wallet could not completely sign the payout.');
        }

        $finalized = $this->rpc->call('finalizepsbt', [$processed['psbt'], true], true);
        if (! is_array($finalized) || ($finalized['complete'] ?? null) !== true
            || ! is_string($finalized['hex'] ?? null) || $finalized['hex'] === ''
            || strlen($finalized['hex']) % 2 !== 0 || ! ctype_xdigit($finalized['hex'])) {
            throw new RuntimeException('Bitcoin Core could not finalize the signed transaction.');
        }

        $decoded = $this->rpc->call('decoderawtransaction', [$finalized['hex']]);
        if (! is_array($decoded) || ! is_string($decoded['txid'] ?? null)) {
            throw new RuntimeException('Bitcoin Core could not decode the finalized transaction.');
        }

        $this->verifier->verifyFinalizedTransaction($decoded, $payout, $amountSats);

        return [
            'hex' => $finalized['hex'],
            'txid' => $decoded['txid'],
            'fee_sats' => $actualFeeSats,
        ];
    }
}
