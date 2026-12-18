<?php

namespace App\Middleware\Contracts\Payments;

use App\Middleware\Payments\ValueObjects\PayoutExecutionOutcome;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;

/** Core payout ledger operations exposed to the Middleware execution boundary. */
interface PayoutSettlementGateway
{
    /** Debit remains on the legacy funding entry point until funding cutover. */
    public function debitForDispatch(BtcMobileMoneyPayout $payout): bool;

    /** Verify the canonical debit journal before a provider submission claim. */
    public function assertDebitPosted(PayoutTransaction $transaction): void;

    /** Finalization is always addressed by the canonical payout transaction. */
    public function settle(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): bool;

    public function fail(PayoutTransaction $transaction, PayoutExecutionOutcome $outcome): void;
}
