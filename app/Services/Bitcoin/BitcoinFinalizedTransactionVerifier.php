<?php

namespace App\Services\Bitcoin;

use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Models\BitcoinPayout;
use RuntimeException;

/**
 * Verifies the finalized Bitcoin transaction against the approved payout.
 * This class performs read-only node checks. It never broadcasts, changes
 * payout state, or releases a reservation.
 */
class BitcoinFinalizedTransactionVerifier
{
    public function __construct(private readonly BitcoinNode $rpc)
    {
    }

    public function satoshisToBtc(int $satoshis): string
    {
        return sprintf(
            '%d.%08d',
            intdiv($satoshis, 100000000),
            $satoshis % 100000000
        );
    }

    public function btcAmountToSatoshis(mixed $amount): int
    {
        if (is_float($amount)) {
            if (! is_finite($amount) || $amount < 0 || $amount > 21000000) {
                throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
            }

            // Bitcoin Core JSON decimals are decoded by Laravel as PHP floats.
            // At the 21-million-BTC supply bound, double precision remains
            // sufficiently fine to round a satoshi-denominated value safely.
            $value = sprintf('%.8F', $amount);
        } elseif (is_int($amount) || is_string($amount)) {
            $value = (string) $amount;
        } else {
            throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
        }

        if (! preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,8}))?$/', $value, $matches)) {
            throw new RuntimeException('Bitcoin Core returned an invalid BTC amount.');
        }

        $whole = $matches[1];
        $fraction = str_pad($matches[2] ?? '', 8, '0');
        $maximumWhole = 21000000;

        if ((int) $whole > $maximumWhole || ((int) $whole === $maximumWhole && (int) $fraction > 0)) {
            throw new RuntimeException('Bitcoin Core returned an amount outside the Bitcoin supply range.');
        }

        return ((int) $whole * 100000000) + (int) $fraction;
    }

    public function verifyFinalizedTransaction(
        array $decoded,
        BitcoinPayout $payout,
        int $expectedAmountSats
    ): void {
        if (
            empty($decoded['txid'])
            || ! preg_match('/^[a-f0-9]{64}$/i', $decoded['txid'])
        ) {
            throw new RuntimeException(
                'The finalized transaction has an invalid transaction ID.'
            );
        }

        if (
            empty($decoded['vout'])
            || ! is_array($decoded['vout'])
        ) {
            throw new RuntimeException(
                'The finalized transaction has no valid outputs.'
            );
        }

        $recipientMatches = 0;

        foreach ($decoded['vout'] as $output) {
            if (
                ! is_array($output)
                || ! isset($output['value'])
                || ! is_array($output['scriptPubKey'] ?? null)
            ) {
                throw new RuntimeException(
                    'The finalized transaction contains an invalid output.'
                );
            }

            $outputSats = $this->btcAmountToSatoshis(
                $output['value']
            );

            $script = $output['scriptPubKey'];

            $addresses = [];

            if (! empty($script['address']) && is_string($script['address'])) {
                $addresses[] = $script['address'];
            }

            if (! empty($script['addresses']) && is_array($script['addresses'])) {
                foreach ($script['addresses'] as $address) {
                    if (is_string($address)) {
                        $addresses[] = $address;
                    }
                }
            }

            $addresses = array_values(array_unique($addresses));

            if (in_array($payout->recipient_address, $addresses, true)) {
                $recipientMatches++;

                if ($outputSats !== $expectedAmountSats) {
                    throw new RuntimeException(
                        'The finalized transaction recipient amount does not match the approved payout.'
                    );
                }

                continue;
            }

            /*
            * Every additional output must be change owned by this wallet.
            * Unknown scripts and external outputs are rejected.
            */
            if (count($addresses) !== 1) {
                throw new RuntimeException(
                    'The finalized transaction contains an unrecognized non-recipient output.'
                );
            }

            $changeAddress = $addresses[0];

            $addressInfo = $this->rpc->call(
                'getaddressinfo',
                [$changeAddress],
                true
            );

            if (
                ! is_array($addressInfo)
                || ! array_key_exists('ismine', $addressInfo)
                || $addressInfo['ismine'] !== true
            ) {
                throw new RuntimeException(
                    'The finalized transaction contains an output that is not owned by the custody wallet.'
                );
            }
        }

        if ($recipientMatches !== 1) {
            throw new RuntimeException(
                'The finalized transaction must contain exactly one output to the approved recipient.'
            );
        }
    }



}
