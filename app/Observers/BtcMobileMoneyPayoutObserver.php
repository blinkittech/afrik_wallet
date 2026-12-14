<?php

namespace App\Observers;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\Payouts\LegacyPayoutCanonicalSynchronizer;

class BtcMobileMoneyPayoutObserver
{
    public function saved(BtcMobileMoneyPayout $payout): void
    {
        app(LegacyPayoutCanonicalSynchronizer::class)->sync($payout);
    }
}
