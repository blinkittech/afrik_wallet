<?php

namespace App\Services\Lightning;

use App\Middleware\Contracts\Nodes\LightningNode;

use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinUserBalanceService;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use App\Services\Ledger\LedgerService;
use App\Services\Security\TwoFactorService;
use App\Services\Developer\DeveloperWebhookEventDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LightningWalletService
{
    use \App\Services\Lightning\Concerns\LightningInvoiceOperations,
        \App\Services\Lightning\Concerns\LightningPaymentAuthorization,
        \App\Services\Lightning\Concerns\LightningPaymentExecution,
        \App\Services\Lightning\Concerns\LightningPaymentReconciliation;

    public function __construct(
        private readonly LightningNode $lnd,
        private readonly LedgerService $ledger,
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly BitcoinNode $bitcoinRpc,
        private readonly TwoFactorService $twoFactor,
        private readonly ActivityLogger $activityLogger,
        private readonly ?DeveloperWebhookEventDispatcher $developerWebhooks = null,
    ) {}

    public function isReady(): bool
    {
        try {
            $this->assertNetworkReady();
            return true;
        } catch (Throwable) {
            return false;
        }
    }



private function assertNetworkReady(): void
{
    if (! config('bitcoin.lightning.enabled')) {
        throw ValidationException::withMessages([
            'lightning' => 'Lightning payments are currently disabled.',
        ]);
    }

    $bitcoinNetwork = (string) config('bitcoin.network');
    $configuredLndNetwork = (string) config('bitcoin.lightning.network');

    if ($bitcoinNetwork === '' || $configuredLndNetwork === '') {
        throw ValidationException::withMessages([
            'lightning' => 'Bitcoin Core and LND network configurations must both be set.',
        ]);
    }

    // Bitcoin Core and LND are validated independently.
    // "main" is Bitcoin Core's canonical chain name.
    $expectedBitcoinCoreChain = match ($bitcoinNetwork) {
        'main', 'mainnet' => 'main',
        'testnet3' => 'test',
        'testnet4' => 'testnet4',
        'regtest' => 'regtest',
        default => null,
    };

    if ($expectedBitcoinCoreChain === null || ! config('bitcoin.enabled')) {
        throw ValidationException::withMessages([
            'lightning' => 'Bitcoin Core RPC must be enabled and AFRIK must use a supported network before Lightning operations can start.',
        ]);
    }

    $bitcoinInfo = $this->bitcoinRpc->getBlockchainInfo();

    if (
        (string) ($bitcoinInfo['chain'] ?? '') !== $expectedBitcoinCoreChain
        || (bool) ($bitcoinInfo['initialblockdownload'] ?? true)
    ) {
        throw ValidationException::withMessages([
            'lightning' => 'The connected Bitcoin Core node is not fully synchronized on AFRIK configured network. No Lightning operation was started.',
        ]);
    }

    $info = $this->lnd->getInfo();

    $actualNetwork = (string) ($info['chains'][0]['network'] ?? '');

    if (
        $actualNetwork !== $configuredLndNetwork
        || ! (bool) ($info['synced_to_chain'] ?? false)
    ) {
        throw ValidationException::withMessages([
            'lightning' => 'The connected LND node is not fully synchronized on its configured Lightning network. No Lightning operation was started.',
        ]);
    }
}

}
