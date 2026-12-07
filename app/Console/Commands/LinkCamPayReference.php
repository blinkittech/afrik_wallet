<?php

namespace App\Console\Commands;

use App\Models\BtcMobileMoneyPayout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LinkCamPayReference extends Command
{
    protected $signature = 'bitcoin:mobile-money:link-provider-reference {transfer_reference} {provider_reference}';
    protected $description = 'Attach a manually verified CamPay transaction reference to an uncertain AFRIK payout for status reconciliation.';

    public function handle(ActivityLogger $activity): int
    {
        $transferReference = (string) $this->argument('transfer_reference');
        $providerReference = (string) $this->argument('provider_reference');

        $payout = BtcMobileMoneyPayout::query()
            ->where('reference', $transferReference)
            ->first();

        if (! $payout) {
            $this->error('AFRIK transfer reference was not found.');
            return self::FAILURE;
        }

        if (! in_array($payout->status, [
            BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
            BtcMobileMoneyPayout::STATUS_PROCESSING,
        ], true) || $payout->provider_reference) {
            $this->error('This transfer is not eligible for manual provider-reference linking.');
            return self::FAILURE;
        }

        $this->warn('Before continuing, verify in CamPay that this provider reference has the exact AFRIK external reference, XAF amount, currency, recipient phone and operator.');
        if (! $this->confirm('Have you independently verified all of those details?')) {
            $this->comment('No changes were made.');
            return self::FAILURE;
        }

        $updated = DB::transaction(function () use ($payout, $providerReference) {
            $locked = BtcMobileMoneyPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->provider_reference || ! in_array($locked->status, [
                BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                BtcMobileMoneyPayout::STATUS_PROCESSING,
            ], true)) {
                return false;
            }

            $locked->forceFill([
                'provider_reference' => $providerReference,
                'provider_checked_at' => null,
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
            ])->save();

            return true;
        }, 3);

        if (! $updated) {
            $this->error('The transfer changed before the provider reference could be linked.');
            return self::FAILURE;
        }

        $activity->log(
            'bitcoin.mobile_money.provider_reference_linked',
            null,
            'An operator linked a manually verified CamPay reference for reconciliation.',
            [
                'transfer_reference' => $transferReference,
                'provider_reference' => $providerReference,
                'performed_via' => 'artisan',
            ]
        );

        $this->info('Provider reference linked. Run bitcoin:mobile-money:reconcile to fetch and validate its status. No payout was submitted.');
        return self::SUCCESS;
    }
}
