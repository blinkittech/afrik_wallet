<?php

namespace Tests\Unit\Providers;

use App\Middleware\Providers\Adapters\Graph\GraphNipPayoutAdapter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GraphNipPayoutAdapterReferenceTest extends TestCase
{
    public function test_extracts_nested_graph_transaction_id_and_ignores_custom_reference(): void
    {
        $payload = [
            'data' => [
                'transaction' => [
                    'transaction_id' => 'eea2b583fb9011f1a0f80affef376fc5',
                    'custom_reference' => 'AFRIK-SBX-LOCAL-REFERENCE',
                    'status' => 'successful',
                ],
            ],
        ];

        self::assertSame(
            'eea2b583fb9011f1a0f80affef376fc5',
            GraphNipPayoutAdapter::extractProviderReference($payload),
        );
    }

    public function test_extracts_nested_payout_id_when_transaction_id_is_absent(): void
    {
        self::assertSame('graph-payout-123', GraphNipPayoutAdapter::extractProviderReference([
            'result' => ['payout' => ['payout_id' => 'graph-payout-123']],
        ]));
    }

    public function test_rejects_conflicting_identifiers_at_the_same_priority(): void
    {
        $this->expectException(RuntimeException::class);
        GraphNipPayoutAdapter::extractProviderReference([
            'transaction' => ['transaction_id' => 'graph-1'],
            'result' => ['transaction_id' => 'graph-2'],
        ]);
    }

    public function test_does_not_treat_afriks_custom_reference_as_provider_reference(): void
    {
        self::assertNull(GraphNipPayoutAdapter::extractProviderReference([
            'data' => ['custom_reference' => 'AFRIK-REFERENCE'],
        ]));
    }

    public function test_normalizes_graph_payout_into_the_canonical_settlement_contract(): void
    {
        $result = GraphNipPayoutAdapter::normalizeResponse([
            'data' => [
                'transaction' => [
                    'transaction_id' => 'eea2b583fb9011f1a0f80affef376fc5',
                    'custom_reference' => 'AFRIK-CANONICAL-REF',
                    'status' => 'Payout Successful',
                    'currency' => 'NGN',
                    'amount' => 10000,
                    'destination_id' => 'destination-123',
                    'destination' => ['account_number' => '6171517954'],
                ],
            ],
        ], null, 'AFRIK-CANONICAL-REF', 'destination-123', '6171517954');

        self::assertSame('graph', $result['provider']);
        self::assertSame('SUCCESSFUL', $result['status']);
        self::assertSame('eea2b583fb9011f1a0f80affef376fc5', $result['reference']);
        self::assertSame('AFRIK-CANONICAL-REF', $result['external_reference']);
        self::assertSame('NGN', $result['currency']);
        self::assertSame(10000, $result['amount']);
        self::assertSame('destination-123', $result['destination_id']);
        self::assertSame('6171517954', $result['to']);
    }

    public function test_rejects_graph_response_for_a_different_afriks_payout_reference(): void
    {
        $this->expectException(RuntimeException::class);
        GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-1',
            'custom_reference' => 'AFRIK-OTHER-REF',
            'status' => 'successful',
            'amount' => 10000,
        ], null, 'AFRIK-EXPECTED-REF');
    }

    public function test_rejects_graph_response_for_a_different_destination(): void
    {
        $this->expectException(RuntimeException::class);
        GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-1',
            'custom_reference' => 'AFRIK-EXPECTED-REF',
            'destination_id' => 'destination-other',
            'status' => 'successful',
            'amount' => 10000,
        ], null, 'AFRIK-EXPECTED-REF', 'destination-expected');
    }

    public function test_rejects_graph_response_for_a_different_beneficiary_account(): void
    {
        $this->expectException(RuntimeException::class);
        GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-1',
            'custom_reference' => 'AFRIK-EXPECTED-REF',
            'status' => 'successful',
            'amount' => 10000,
            'destination' => ['account_number' => '0000000000'],
        ], null, 'AFRIK-EXPECTED-REF', null, '6171517954');
    }

    public function test_rejects_ambiguous_amounts_in_graph_reconciliation_response(): void
    {
        $this->expectException(RuntimeException::class);
        GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-1',
            'status' => 'successful',
            'amount' => 10000,
            'payout' => ['amount' => 20000],
        ], null, 'AFRIK-EXPECTED-REF');
    }

    public function test_uses_expected_local_reference_only_when_graph_does_not_echo_custom_reference(): void
    {
        $result = GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-1',
            'status' => 'processing',
            'currency' => 'NGN',
            'amount' => 10000,
        ], null, 'AFRIK-EXPECTED-REF');

        self::assertSame('AFRIK-EXPECTED-REF', $result['external_reference']);
        self::assertSame('PROCESSING', $result['status']);
    }


    public function test_normalized_graph_success_satisfies_the_shared_outcome_factory_contract(): void
    {
        $transaction = new \App\Models\PayoutTransaction([
            'reference' => 'AFRIK-CANONICAL-REF',
            'provider' => 'graph',
            'currency_code' => 'NGN',
            'recipient_reference' => '6171517954',
            'recipient_details' => ['account_number' => '6171517954'],
            'operator' => null,
        ]);
        $normalized = GraphNipPayoutAdapter::normalizeResponse([
            'transaction_id' => 'graph-transaction-1',
            'custom_reference' => 'AFRIK-CANONICAL-REF',
            'status' => 'Payout Successful',
            'currency' => 'NGN',
            'amount' => 10000,
            'destination' => ['account_number' => '6171517954'],
        ], null, 'AFRIK-CANONICAL-REF', null, '6171517954');

        $outcome = (new \App\Middleware\Payments\Payouts\PayoutExecutionOutcomeFactory())
            ->fromProviderResult($transaction, $normalized);

        self::assertSame('AFRIK-CANONICAL-REF', $outcome->payoutReference);
        self::assertSame(10000, $outcome->recipientAmount);
        self::assertSame('NGN', $outcome->currency);
    }

}
