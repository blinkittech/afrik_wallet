<?php

namespace App\Middleware\Payments\Payouts\Adapters;

use App\Middleware\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Middleware\Payments\Payouts\BtcMobileMoneySettlementService;
use App\Middleware\Payments\Payouts\PayoutSettlementService;

/** Middleware adapter for BTC debit and canonical payout finalization. */
final class BtcMobileMoneySettlementGatewayAdapter implements PayoutSettlementGateway
{
    public function __construct(
        private readonly BtcMobileMoneySettlementService $debitSettlement,
        private readonly PayoutSettlementService $payoutSettlement,
    ) {
    }

    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool
    {
        return $this->debitSettlement->debitForDispatch($payout);
    }

    public function assertDebitPosted(PayoutTransaction $transaction): void
    {
        $this->payoutSettlement->assertDebitPosted($transaction);
    }

    public function settle(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): bool
    {
        return $this->payoutSettlement->settle($transaction, $outcome);
    }

    public function fail(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): void
    {
        $this->payoutSettlement->fail($transaction, $outcome);
    }
}
