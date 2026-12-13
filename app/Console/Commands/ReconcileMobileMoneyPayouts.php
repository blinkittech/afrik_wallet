<?php

namespace App\Console\Commands;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Bitcoin\BtcMobileMoneyTransferService;
use App\Services\Bitcoin\BtcMobileMoneyPayoutDispatchService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileMobileMoneyPayouts extends Command
{
    protected $signature = 'bitcoin:mobile-money:reconcile {--limit=50}';
    protected $description = 'Reconcile pending CamPay BTC to Mobile Money payouts without resubmitting withdrawals.';

    public function handle(BtcMobileMoneyTransferService $transfers, BtcMobileMoneyPayoutDispatchService $dispatch): int
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Services\Providers\FiatPayoutProviderRegistry::defaultEnabled()) {
            $this->info('BTC to Mobile Money is disabled; no provider calls were made.');
            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));

        // Recover payouts whose BTC debit committed but whose immediate
        // CamPay submission did not start. Call the shared dispatcher directly
        // so recovery does not depend on a queue worker being online.
        $unclaimed = BtcMobileMoneyPayout::query()
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNull('reservation_released_at')
            ->whereNull('submission_started_at')
            ->whereNull('provider_reference')
            ->whereNull('provider_checked_at')
            ->orderBy('id')->limit($limit)->get();

        foreach ($unclaimed as $payout) {
            try {
                $dispatch->dispatch((int) $payout->id);
                $this->line('Dispatch recovery checked ' . $payout->reference);
            } catch (Throwable $exception) {
                report($exception);
                $this->warn('Could not dispatch ' . $payout->reference . '; the existing debit remains posted.');
            }
        }

        // Internal wallet payouts retain the existing two-minute response
        // window. Externally funded payouts get five minutes after dispatch.
        // A timeout is NOT a refund or permission to resubmit: the original
        // BTC debit remains posted and reserved until CamPay's outcome is known.
        BtcMobileMoneyPayout::query()
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNotNull('ledger_posted_at')
            ->whereNotNull('submission_started_at')
            ->where(function ($query) {
                $query->where(function ($internal) {
                    $internal->where('funding_source', 'internal')
                        ->where('submission_started_at', '<=', now()->subMinutes(2));
                })->orWhere(function ($external) {
                    $external->where('funding_source', 'external')
                        ->where('submission_started_at', '<=', now()->subMinutes(5));
                });
            })
            ->update([
                'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                'failure_reason' => 'No CamPay feedback was received within the configured response window. The payout is awaiting reconciliation. The BTC debit remains posted and reserved. AFRIK will not submit it again.',
                'updated_at' => now(),
            ]);

        $items = BtcMobileMoneyPayout::query()
            ->whereNotNull('provider_reference')
            ->whereIn('status', [
                BtcMobileMoneyPayout::STATUS_PROCESSING,
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
            ])
            ->where(function ($query) {
                $query->whereNull('provider_checked_at')
                    ->orWhere('provider_checked_at', '<=', now()->subMinute());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($items as $payout) {
            try {
                $transfers->reconcile($payout);
                $this->line('Reconciled ' . $payout->reference);
            } catch (Throwable $exception) {
                report($exception);
                $this->warn('Could not reconcile ' . $payout->reference . '; reservation remains active.');
            }
        }

        return self::SUCCESS;
    }
}
