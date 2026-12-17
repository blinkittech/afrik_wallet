<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

class BitcoinPayoutRecoveryBoundaryTest extends TestCase
{
    public function test_recovery_is_separated_from_transaction_construction_and_uses_persisted_raw_transaction(): void
    {
        $recovery = file_get_contents(
            app_path('Services/Bitcoin/BitcoinPayoutRecoveryService.php')
        );
        $this->assertIsString($recovery);

        foreach ([
            'walletcreatefundedpsbt',
            'createfundedpsbt',
            'walletprocesspsbt',
            'finalizepsbt',
        ] as $constructionRpcMethod) {
            $this->assertStringNotContainsString(
                "'{$constructionRpcMethod}'",
                $recovery,
                "Recovery must never construct or sign a replacement transaction [{$constructionRpcMethod}]."
            );
        }

        $this->assertStringContainsString("'decoderawtransaction'", $recovery);
        $this->assertStringContainsString('$rawTransaction = $payout->signed_transaction_hex;', $recovery);
        $this->assertStringContainsString('new BitcoinPayoutBroadcastCoordinator(', $recovery);
        $this->assertStringContainsString('))->broadcast(', $recovery);
        $this->assertStringNotContainsString("'sendrawtransaction'", $recovery);
        $this->assertStringContainsString('reconcileWithinLock', $recovery);
        $this->assertStringContainsString('broadcast_attempted_at', $recovery);
        $this->assertStringContainsString('bitcoin.payout_recovery_started', $recovery);
    }

    public function test_execution_delegates_recovery_and_supplies_existing_safety_policies(): void
    {
        $execution = file_get_contents(
            app_path('Services/Bitcoin/BitcoinPayoutExecutionService.php')
        );
        $this->assertIsString($execution);

        $this->assertStringContainsString(
            'return $this->recoveryService()->recover($payout);',
            $execution
        );
        $this->assertStringContainsString(
            '$this->reconciliationService()->reconcileWithinLock($payout)',
            $execution
        );
        $this->assertStringContainsString(
            'new BitcoinPayoutRecoveryService(',
            $execution
        );
    }
}
