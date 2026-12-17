<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

class BitcoinPayoutReconciliationBoundaryTest extends TestCase
{
    public function test_reconciliation_is_separated_from_transaction_construction_and_broadcast(): void
    {
        $reconciliation = file_get_contents(
            app_path('Services/Bitcoin/BitcoinPayoutReconciliationService.php')
        );
        $this->assertIsString($reconciliation);

        foreach ([
            'createfundedpsbt',
            'walletprocesspsbt',
            'finalizepsbt',
            'testmempoolaccept',
            'sendrawtransaction',
        ] as $executionOnlyRpcMethod) {
            $this->assertStringNotContainsString(
                "'{$executionOnlyRpcMethod}'",
                $reconciliation,
                "Reconciliation must not perform execution RPC [{$executionOnlyRpcMethod}]."
            );
        }

        $this->assertStringContainsString('gettransaction', $reconciliation);
        $this->assertStringContainsString('getmempoolentry', $reconciliation);
        $this->assertStringContainsString('reconcileWithinLock', $reconciliation);
    }

    public function test_execution_delegates_reconciliation_and_recovery_reuses_the_locked_boundary(): void
    {
        $execution = file_get_contents(
            app_path('Services/Bitcoin/BitcoinPayoutExecutionService.php')
        );
        $this->assertIsString($execution);

        $this->assertStringContainsString(
            'return $this->reconciliationService()->reconcile($payout);',
            $execution
        );
        $this->assertStringContainsString(
            '$this->reconciliationService()->reconcileWithinLock($payout)',
            $execution
        );
        $this->assertStringNotContainsString(
            'private function reconcileLocked(',
            $execution
        );
    }
}
