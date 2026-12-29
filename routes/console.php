<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/* Operational scheduler heartbeat, used by the admin health endpoint. */
Schedule::command('afrik:ops-heartbeat')
    ->everyMinute()
    ->withoutOverlapping(2);

/*
|--------------------------------------------------------------------------
| Bitcoin Deposit Scanning
|--------------------------------------------------------------------------
*/

Schedule::command('bitcoin:scan-deposits --network=testnet4')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('bitcoin:scan-deposits --network=main')
    ->everyMinute()
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Authorized Bitcoin Payout Processing
|--------------------------------------------------------------------------
*/

Schedule::command('bitcoin:payouts:process --limit=25 --network=testnet4')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('bitcoin:payouts:process --limit=25 --network=main')
    ->everyMinute()
    ->withoutOverlapping(5);

/*
|--------------------------------------------------------------------------
| Bitcoin Payout Reconciliation
|--------------------------------------------------------------------------
*/

Schedule::command('bitcoin:payouts:reconcile --network=testnet4')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('bitcoin:payouts:reconcile --network=main')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('bitcoin:payouts:expire-authorizations --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('compliance:expire-fiat-review-reservations --limit=100')
    ->everyMinute()
    ->withoutOverlapping();


/*
|--------------------------------------------------------------------------
| AFRIK to N9NE notification outbox dispatch
|--------------------------------------------------------------------------
*/
Schedule::command('bitcoin:notifications:send --limit=50')
    ->everyMinute()
    ->withoutOverlapping(5);


/*
|--------------------------------------------------------------------------
| Canonical BTC-to-fiat payout reconciliation
|--------------------------------------------------------------------------
*/
Schedule::command('bitcoin:mobile-money:reconcile --limit=50')
    ->everyMinute()
    ->withoutOverlapping(5);

/* External Bitcoin funding recovery for BTC to Mobile Money. */
Schedule::command('bitcoin:mobile-money:funding-reconcile --limit=50')
    ->everyMinute()
    ->withoutOverlapping(5);


/*
|--------------------------------------------------------------------------
| Developer API request-log retention
|--------------------------------------------------------------------------
|
| Keep operational request logs for 30 days to limit database growth.
|
*/
Schedule::command('afrik:developer-api-prune-requests --days=30')
    ->dailyAt('02:30')
    ->withoutOverlapping();



/*
|--------------------------------------------------------------------------
| Developer Webhook Delivery Recovery
|--------------------------------------------------------------------------
|
| Recover pending webhook deliveries whose queue jobs may have been lost.
| The command uses database reservations to prevent duplicate dispatches.
|
*/

Schedule::command('app:recover-developer-webhook-deliveries --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);




// Automatically update expired developer payment requests.
Schedule::command('app:expire-developer-payment-requests --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);

// Expire collection quote windows while continuing to monitor their Bitcoin addresses for late deposits.
Schedule::command('app:expire-bitcoin-collection-sessions --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);

/* Lightning invoice reconciliation, disabled automatically while LND_ENABLED=false. */
Schedule::command('bitcoin:mobile-money:lightning-reconcile --limit=50')
    ->everyMinute()
    ->withoutOverlapping(5);

/* Generic user Lightning wallet invoice and payment reconciliation. */
Schedule::command('bitcoin:lightning-wallet:reconcile --limit=50')
    ->everyMinute()
    ->withoutOverlapping(5);
