<?php

namespace App\Core\Payments\Adapters;

use App\Core\Contracts\Payments\PayoutSettlementGateway;
use App\Middleware\Contracts\Payments\PayoutSettlement;
use App\Models\BtcMobileMoneyPayout;
use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Services\Bitcoin\BtcMobileMoneySettlementService;

/**
 * Bridges the new Core contract to the existing, audited settlement service.
 * Ledger posting and payout invariants remain owned by the existing service.
 */
class CorePayoutSettlementAdapter implements PayoutSettlementGateway, PayoutSettlement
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
