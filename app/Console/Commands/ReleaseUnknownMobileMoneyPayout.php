<?php

namespace App\Console\Commands;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Activity\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReleaseUnknownMobileMoneyPayout extends Command
{
    protected $signature = 'bitcoin:mobile-money:release-unknown {transfer_reference}';
    protected $description = 'Release a BTC reservation only after an operator verifies no CamPay disbursement exists for the transfer.';

    public function handle(ActivityLogger $activity): int
    {
        $reference = (string) $this->argument('transfer_reference');
        $payout = BtcMobileMoneyPayout::query()->where('reference', $reference)->first();

        if (! $payout) {
            $this->error('AFRIK transfer reference was not found.');
            return self::FAILURE;
        }

        if ($payout->status !== BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
            || $payout->provider_reference
            || ! $payout->reserved_at
            || ! $payout->submission_started_at
            || $payout->reservation_released_at
            || $payout->ledger_posted_at
            || $payout->submission_started_at?->gt(now()->subMinutes(15))) {
            $this->error('This transfer is not eligible for manual reservation release.');
            return self::FAILURE;
        }

        $this->error('Only continue after checking CamPay transaction history and confirming that no payout was accepted for this exact AFRIK external reference.');
        if (! $this->confirm('Have you verified that no CamPay payout exists and no recipient received XAF?')) {
            $this->comment('No changes were made.');
            return self::FAILURE;
        }

        $updated = DB::transaction(function () use ($payout) {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
                || $locked->provider_reference
                || $locked->reservation_released_at
                || $locked->ledger_posted_at) {
                return false;
            }

            $locked->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                'reservation_released_at' => now(),
                'failure_reason' => 'Operator verified in CamPay that no disbursement was accepted.',
                'provider_status' => 'NOT_FOUND_VERIFIED',
                'provider_checked_at' => now(),
            ])->save();

            return true;
        }, 3);

        if (! $updated) {
            $this->error('The transfer changed before its reservation could be released.');
            return self::FAILURE;
        }

        $activity->log(
            'bitcoin.mobile_money.unknown_reservation_released',
            null,
            'An operator released an uncertain BTC reservation after verifying no CamPay payout exists.',
            ['transfer_reference' => $reference, 'performed_via' => 'artisan']
        );

        $this->info('BTC reservation released. No CamPay payout was submitted by this command.');
        return self::SUCCESS;
    }
}
