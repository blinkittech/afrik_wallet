<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

class BitcoinPayoutOrchestrationBoundaryTest extends TestCase
{
    public function test_execution_service_delegates_all_extracted_workflows(): void
    {
        $root = dirname(__DIR__, 3);
        $execution = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutExecutionService.php'
        );

        self::assertIsString($execution);
        self::assertStringContainsString('broadcastCoordinator()->broadcast(', $execution);
        self::assertStringContainsString('ledgerSettlementService()->settle($payout)', $execution);
        self::assertStringContainsString('reconciliationService()->reconcile($payout)', $execution);
        self::assertStringContainsString('recoveryService()->recover($payout)', $execution);
        self::assertStringContainsString('failureHandler()->failBeforeBroadcast(', $execution);

        self::assertStringNotContainsString('LedgerJournalPoster', $execution);
        self::assertStringNotContainsString("'sendrawtransaction'", $execution);
        self::assertStringNotContainsString("'testmempoolaccept'", $execution);
        self::assertStringNotContainsString('persistPayoutReview(', $execution);
        self::assertStringNotContainsString('isTransactionNotInMempool(', $execution);
    }
}
