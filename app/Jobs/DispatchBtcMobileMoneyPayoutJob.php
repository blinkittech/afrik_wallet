<?php

namespace App\Jobs;

use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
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

    public function __construct(public int $payoutId, public bool $canonical = false) {}

    public function handle(PayoutExecutionOrchestrator $dispatch): void
    {
        if ($this->canonical) {
            $dispatch->dispatchCanonical($this->payoutId);
            return;
        }

        $dispatch->dispatch($this->payoutId);
    }
}
