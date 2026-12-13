<?php

namespace App\Middleware\Contracts\Payments;

use App\Models\BtcMobileMoneyPayout;

/** Financial settlement boundary exposed by Core to Middleware. */
interface PayoutSettlement
{
    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool;

    public function settle(BtcMobileMoneyPayout $payout, array $providerResult): bool;

    public function fail(BtcMobileMoneyPayout $payout, array $providerResult): void;
}
