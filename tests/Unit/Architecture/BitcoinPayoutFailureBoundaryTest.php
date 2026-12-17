<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

class BitcoinPayoutFailureBoundaryTest extends TestCase
{
    public function test_execution_delegates_definitive_failure_policy(): void
    {
        $root = dirname(__DIR__, 3);
        $execution = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutExecutionService.php'
        );
        $handler = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutFailureHandler.php'
        );

        self::assertIsString($execution);
        self::assertIsString($handler);
        self::assertStringContainsString('failureHandler()->failBeforeBroadcast(', $execution);
        self::assertStringContainsString('BitcoinPayoutFailureHandler(', $execution);

        foreach ([
            'dispatchBitcoinPayoutFailed',
            'SharedTransactionLimitService',
        ] as $policyDetail) {
            self::assertStringNotContainsString(
                $policyDetail,
                $execution,
                "Execution orchestration must not own failure policy [{$policyDetail}]."
            );
        }

        self::assertStringContainsString('broadcast_attempted_at', $handler);
        self::assertStringContainsString('STATUS_BROADCAST_UNKNOWN', $handler);
        self::assertStringContainsString('reservation_released_at', $handler);
        self::assertStringContainsString('dispatchBitcoinPayoutFailed', $handler);
        self::assertStringContainsString('SharedTransactionLimitService', $handler);
        self::assertStringContainsString('btc_layer1_send', $handler);
    }

    public function test_failure_handler_only_releases_after_definitive_prebroadcast_failure(): void
    {
        $root = dirname(__DIR__, 3);
        $handler = file_get_contents(
            $root . '/app/Services/Bitcoin/BitcoinPayoutFailureHandler.php'
        );

        self::assertIsString($handler);
        $attemptGuard = strpos($handler, '$locked->broadcast_attempted_at !== null');
        $release = strpos($handler, "'reservation_released_at' =>");

        self::assertNotFalse($attemptGuard);
        self::assertNotFalse($release);
        self::assertLessThan($release, $attemptGuard);
        self::assertStringContainsString('STATUS_BROADCAST_UNKNOWN', $handler);
        self::assertStringContainsString('! $allowPreparedTransaction', $handler);
    }
}
