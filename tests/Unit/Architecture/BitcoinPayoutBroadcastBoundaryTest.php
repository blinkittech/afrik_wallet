<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

class BitcoinPayoutBroadcastBoundaryTest extends TestCase
{
    public function test_execution_and_recovery_delegate_rpc_submission_to_broadcast_coordinator(): void
    {
        $root = dirname(__DIR__, 3);

        $execution = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutExecutionService.php'
        );
        $recovery = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutRecoveryService.php'
        );
        $coordinator = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutBroadcastCoordinator.php'
        );

        self::assertIsString($execution);
        self::assertIsString($recovery);
        self::assertIsString($coordinator);

        self::assertStringContainsString('broadcastCoordinator()->broadcast(', $execution);
        self::assertStringContainsString('BitcoinPayoutBroadcastCoordinator(', $recovery);

        self::assertStringNotContainsString("'sendrawtransaction'", $execution);
        self::assertStringNotContainsString("'testmempoolaccept'", $execution);
        self::assertStringNotContainsString("'sendrawtransaction'", $recovery);
        self::assertStringNotContainsString("'testmempoolaccept'", $recovery);

        self::assertStringContainsString("'testmempoolaccept'", $coordinator);
        self::assertStringContainsString("'sendrawtransaction'", $coordinator);

        self::assertStringNotContainsString('createpsbt', strtolower($coordinator));
        self::assertStringNotContainsString('walletprocesspsbt', strtolower($coordinator));
        self::assertStringNotContainsString('finalizepsbt', strtolower($coordinator));
    }

    public function test_coordinator_marks_uncertainty_before_submission_and_never_releases_reservation(): void
    {
        $root = dirname(__DIR__, 3);
        $source = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutBroadcastCoordinator.php'
        );

        self::assertIsString($source);

        $uncertain = strpos($source, "'status' => BitcoinPayout::STATUS_BROADCAST_UNKNOWN");
        $submit = strpos($source, "'sendrawtransaction'");

        self::assertNotFalse($uncertain);
        self::assertNotFalse($submit);
        self::assertLessThan($submit, $uncertain);

        self::assertStringNotContainsString('reservation_released_at', $source);
        self::assertStringNotContainsString('reservationReleased', $source);
        self::assertStringContainsString(
            'bitcoin.payout_recovery_rejected_reservation_retained',
            $source
        );
        self::assertStringContainsString(
            'The reservation remains active because a previous broadcast may have succeeded.',
            $source
        );
    }
}
