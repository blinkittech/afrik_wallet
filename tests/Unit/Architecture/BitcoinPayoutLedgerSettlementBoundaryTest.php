<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

class BitcoinPayoutLedgerSettlementBoundaryTest extends TestCase
{
    public function test_execution_delegates_ledger_posting_to_settlement_service(): void
    {
        $root = dirname(__DIR__, 3);
        $execution = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutExecutionService.php'
        );
        $settlement = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutLedgerSettlementService.php'
        );

        $this->assertIsString($execution);
        $this->assertIsString($settlement);

        foreach ([
            'LedgerAccount',
            'LedgerEntry',
            'LedgerTransaction',
            'LedgerJournalPoster',
        ] as $ledgerImplementationDetail) {
            $this->assertStringNotContainsString(
                $ledgerImplementationDetail,
                $execution,
                "Bitcoin payout execution must not own ledger implementation detail [{$ledgerImplementationDetail}]."
            );
        }

        $this->assertStringContainsString('ledgerSettlementService()->settle($payout)', $execution);
        $this->assertStringContainsString('LedgerJournalPoster', $settlement);
        $this->assertStringContainsString('lockForUpdate()', $settlement);
        $this->assertStringContainsString('ledger_posted_at', $settlement);
        $this->assertStringContainsString('SharedTransactionLimitService', $settlement);
    }
}
