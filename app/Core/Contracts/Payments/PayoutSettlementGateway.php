<?php

namespace App\Core\Contracts\Payments;

use App\Models\BtcMobileMoneyPayout;

/** Public Core contract for payout ledger operations requested by Middleware. */
interface PayoutSettlementGateway
{
    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool;

    public function settle(BtcMobileMoneyPayout $payout, array $providerResult): bool;

    public function fail(BtcMobileMoneyPayout $payout, array $providerResult): void;
}
