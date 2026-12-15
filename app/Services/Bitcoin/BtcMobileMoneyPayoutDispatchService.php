<?php

namespace App\Services\Bitcoin;

use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;

/** @deprecated Compatibility facade. Provider execution belongs to Middleware. */
class BtcMobileMoneyPayoutDispatchService
{
    public function __construct(private readonly PayoutExecutionOrchestrator $orchestrator)
    {
    }

    public function queue(BtcMobileMoneyPayout $payout): void
    {
        $this->orchestrator->queue($payout);
    }

    public function queueCanonical(PayoutTransaction $transaction): void
    {
        $this->orchestrator->queueCanonical($transaction);
    }

    public function dispatchCanonical(int $transactionId): bool
    {
        return $this->orchestrator->dispatchCanonical($transactionId);
    }

    public function assertReady(?BtcMobileMoneyPayout $payout = null): void
    {
        $this->orchestrator->assertReady($payout);
    }

    public function dispatch(int $payoutId): bool
    {
        return $this->orchestrator->dispatch($payoutId);
    }

    public function reconcile(BtcMobileMoneyPayout $payout): void
    {
        $this->orchestrator->reconcile($payout);
    }
}
