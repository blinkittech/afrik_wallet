<?php

namespace App\Middleware\Contracts\Payments;

use App\Models\BtcMobileMoneyPayout;
use App\Core\Payments\ValueObjects\PayoutExecutionOutcome;

/** Financial settlement boundary exposed by Core to Middleware. */
interface PayoutSettlement
{
    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool;

    public function settle(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): bool;

    public function fail(BtcMobileMoneyPayout $payout, PayoutExecutionOutcome $outcome): void;
}
