<?php

namespace App\Console\Commands;

use App\Services\Lightning\LightningWalletService;
use App\Services\Bitcoin\BitcoinRpcClient;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use Illuminate\Console\Command;
use Throwable;

class ReconcileLightningWalletPayments extends Command
{
    protected $signature = 'bitcoin:lightning-wallet:reconcile {--limit=50}';
    protected $description = 'Reconcile AFRIK user Lightning wallet invoices and outgoing payments with LND.';

    public function handle(
        LightningWalletService $lightning,
        BitcoinRpcClient $bitcoin,
        LndNodeAdapter $lnd
    ): int {
        $limit = (int) $this->option('limit');
        $updated = 0;
        $hadFailure = false;

        foreach (['main' => 'mainnet', 'testnet4' => 'testnet4'] as $bitcoinNetwork => $lndNetwork) {
            $bitcoinProfile = config('bitcoin.networks.' . $bitcoinNetwork);
            $lndProfile = config('bitcoin.lightning_profiles.' . $lndNetwork);
            if (! is_array($bitcoinProfile) || ! (bool) ($bitcoinProfile['enabled'] ?? false)
                || ! is_array($lndProfile) || ! (bool) ($lndProfile['enabled'] ?? false)) {
                continue;
            }

            $previousNetwork = config('bitcoin.network');
            $previousBitcoinEnabled = config('bitcoin.enabled');
            config(['bitcoin.network' => $bitcoinNetwork, 'bitcoin.enabled' => true]);
            try {
                $count = $bitcoin->withNetwork($bitcoinNetwork, fn () => $lnd->withNetwork(
                    $lndNetwork,
                    fn () => $lightning->isReady() ? $lightning->reconcile($limit) : 0
                ));
                $updated += $count;
                $this->info("{$lndNetwork} Lightning reconciliation completed. {$count} payment record(s) updated.");
            } catch (Throwable $exception) {
                $hadFailure = true;
                report($exception);
                $this->error("{$lndNetwork} Lightning reconciliation failed. See application logs.");
            } finally {
                config(['bitcoin.network' => $previousNetwork, 'bitcoin.enabled' => $previousBitcoinEnabled]);
            }
        }

        if ($updated === 0 && ! $hadFailure) {
            $this->comment('No enabled, independently configured Lightning network profiles were available.');
        }

        return $hadFailure ? self::FAILURE : self::SUCCESS;
    }
}
