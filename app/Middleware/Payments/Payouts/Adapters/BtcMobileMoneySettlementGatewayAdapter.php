<?php

namespace App\Middleware\Payments\Payouts\Adapters;

use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;

/** Middleware-side compatibility adapter for the existing audited settlement implementation. */
final class BtcMobileMoneySettlementGatewayAdapter implements PayoutSettlementGateway
{
    public function __construct(private readonly BtcMobileMoneySettlementService $settlement)
    {
    }

    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool
    {
        return $this->settlement->debitForDispatch($payout);
    }

    public function settle(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): bool
    {
        return $this->settlement->settle($payout, $outcome);
    }

    public function fail(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): void
    {
        $this->settlement->fail($payout, $outcome);
    }
}
