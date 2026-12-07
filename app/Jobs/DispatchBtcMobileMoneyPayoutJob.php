<?php

namespace App\Jobs;

use App\Services\Bitcoin\BtcMobileMoneyPayoutDispatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchBtcMobileMoneyPayoutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(public int $payoutId) {}

    public function handle(BtcMobileMoneyPayoutDispatchService $dispatch): void
    {
        $dispatch->dispatch($this->payoutId);
    }
}
