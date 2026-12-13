<?php

namespace App\Core\Contracts\Payments;

use App\Models\BtcMobileMoneyPayout;
use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;

/** Public Core contract for payout ledger operations requested by Middleware. */
interface PayoutSettlementGateway
{
    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool;

    public function settle(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): bool;

    public function fail(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): void;
}
