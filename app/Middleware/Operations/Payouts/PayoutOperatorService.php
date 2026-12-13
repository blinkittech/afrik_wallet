<?php

namespace App\Middleware\Operations\Payouts;

use App\Models\BtcMobileMoneyPayout;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Audited operator actions for exceptional payout reconciliation cases. */
final class PayoutOperatorService
{
    public function __construct(private readonly ActivityLogger $activityLogger)
    {
    }

    public function linkProviderReference(string $transferReference, string $providerReference): bool
    {
        $transferReference = trim($transferReference);
        $providerReference = trim($providerReference);

        if ($transferReference === '' || $providerReference === '' || strlen($providerReference) > 255) {
            return false;
        }

        $payout = BtcMobileMoneyPayout::query()->where('reference', $transferReference)->first();
        if (! $payout) {
            return false;
        }

        $updated = DB::transaction(function () use ($payout, $providerReference): bool {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_PROCESSING,
            ], true) || $locked->provider_reference !== null
                || $locked->reservation_released_at !== null
                || $locked->ledger_posted_at === null
                || $locked->submission_started_at === null
                || BtcMobileMoneyPayout::query()
                    ->where('provider_reference', $providerReference)
                    ->where('id', '<>', $locked->id)
                    ->exists()) {
                return false;
            }

            $locked->forceFill([
                'provider_reference' => $providerReference,
                'provider_checked_at' => null,
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            ])->save();

            return true;
        }, 3);

        if ($updated) {
            $this->activityLogger->log(
                'bitcoin.mobile_money.provider_reference_linked',
                null,
                'An operator linked a manually verified provider reference for payout reconciliation.',
                [
                    'transfer_reference' => $transferReference,
                    'provider_reference' => $providerReference,
                    'provider' => $payout->provider,
                    'performed_via' => 'artisan',
                ]
            );
        }

        return $updated;
    }

    public function releaseUnknownReservation(string $transferReference): bool
    {
        $transferReference = trim($transferReference);
        if ($transferReference === '') {
            return false;
        }

        $payout = BtcMobileMoneyPayout::query()->where('reference', $transferReference)->first();
        if (! $payout) {
            return false;
        }

        $updated = DB::transaction(function () use ($payout): bool {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
                || $locked->provider_reference !== null
                || $locked->reserved_at === null
                || $locked->submission_started_at === null
                || $locked->reservation_released_at !== null
                || $locked->ledger_posted_at !== null
                || $locked->submission_started_at->gt(now()->subMinutes(15))) {
                return false;
            }

            $locked->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                'reservation_released_at' => now(),
                'failure_reason' => 'Operator verified with the assigned payout provider that no disbursement was accepted.',
                'provider_status' => 'NOT_FOUND_VERIFIED',
                'provider_checked_at' => now(),
            ])->save();

            return true;
        }, 3);

        if ($updated) {
            $this->activityLogger->log(
                'bitcoin.mobile_money.unknown_reservation_released',
                null,
                'An operator released an uncertain BTC reservation after verifying with the assigned provider that no payout exists.',
                ['transfer_reference' => $transferReference, 'provider' => $payout->provider, 'performed_via' => 'artisan']
            );
        }

        return $updated;
    }
}
