<?php

namespace App\Services\Bitcoin;

use App\Models\BitcoinPayout;
use App\Models\BtcMobileMoneyPayout;
use App\Models\BitcoinTransaction;
use App\Models\LightningPayment;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class BitcoinBalanceService
{
    public function __construct(
        private BitcoinCustomerBalanceService $customerBalance
    ) {
    }

    public function getSummary(User $user, ?string $network = null): array
    {
        $accounts = LedgerAccount::query()
            ->where('user_id', $user->getKey())
            ->where('asset', 'BTC')
            ->where('account_type', 'liability')
            ->where('status', 'active')
            ->whereNotNull('wallet_id')
            ->whereNotNull('network')
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->get();

        $balances = [];

        foreach ($accounts as $account) {
            $networkName = $account->network;

            $balances[$networkName] = ($balances[$networkName] ?? 0)
                + $this->customerBalance->getPostedBalanceForAccount($account);
        }

        $reservedByNetwork = BitcoinPayout::query()
            ->where('user_id', $user->getKey())
            ->when(
                $network !== null,
                fn ($query) => $query->where('network', $network)
            )
            ->reservingBalance()
            ->selectRaw('network, COALESCE(SUM(total_debit_sats), 0) AS reserved_sats')
            ->groupBy('network')
            ->get()
            ->keyBy('network');

        $mobileMoneyReserved = BtcMobileMoneyPayout::query()
            ->where('user_id', $user->getKey())
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->reservingBalance()
            ->selectRaw('network, COALESCE(SUM(amount_sats), 0) AS reserved_sats')
            ->groupBy('network')
            ->get();

        foreach ($mobileMoneyReserved as $mobileMoneyReservation) {
            $existing = $reservedByNetwork->get($mobileMoneyReservation->network);
            if ($existing) {
                $existing->reserved_sats = (int) $existing->reserved_sats + (int) $mobileMoneyReservation->reserved_sats;
            } else {
                $reservedByNetwork->put($mobileMoneyReservation->network, (object) [
                    'network' => $mobileMoneyReservation->network,
                    'reserved_sats' => (int) $mobileMoneyReservation->reserved_sats,
                ]);
            }
        }

        $lightningReserved = LightningPayment::query()
            ->where('user_id', $user->getKey())
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->reservingBalance()
            ->selectRaw('network, COALESCE(SUM(total_debit_sats), 0) AS reserved_sats')
            ->groupBy('network')->get();

        foreach ($lightningReserved as $reservation) {
            $existing = $reservedByNetwork->get($reservation->network);
            if ($existing) {
                $existing->reserved_sats = (int) $existing->reserved_sats + (int) $reservation->reserved_sats;
            } else {
                $reservedByNetwork->put($reservation->network, (object) [
                    'network' => $reservation->network,
                    'reserved_sats' => (int) $reservation->reserved_sats,
                ]);
            }
        }

        $pendingQuery = BitcoinTransaction::query()
            ->where('user_id', $user->getKey())
            ->whereNull('credited_at')
            ->whereIn('status', ['detected', 'confirming', 'confirmed']);

        if ($network !== null) {
            $pendingQuery->where('network', $network);
        }

        $pendingByNetwork = $pendingQuery
            ->selectRaw('network, COALESCE(SUM(amount_sats), 0) AS pending_sats')
            ->selectRaw('COUNT(*) AS pending_count')
            ->groupBy('network')
            ->get()
            ->keyBy('network');

        $lightningPending = LightningPayment::query()
            ->where('user_id', $user->getKey())
            ->where('direction', LightningPayment::DIRECTION_INCOMING)
            ->whereIn('status', [LightningPayment::STATUS_PENDING, LightningPayment::STATUS_SUCCEEDED])
            ->whereNull('ledger_posted_at')
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->selectRaw('network, COALESCE(SUM(amount_sats), 0) AS pending_sats')
            ->selectRaw('COUNT(*) AS pending_count')
            ->groupBy('network')->get();

        foreach ($lightningPending as $pendingInvoice) {
            $existing = $pendingByNetwork->get($pendingInvoice->network);
            if ($existing) {
                $existing->pending_sats = (int) $existing->pending_sats + (int) $pendingInvoice->pending_sats;
                $existing->pending_count = (int) $existing->pending_count + (int) $pendingInvoice->pending_count;
            } else {
                $pendingByNetwork->put($pendingInvoice->network, (object) [
                    'network' => $pendingInvoice->network,
                    'pending_sats' => (int) $pendingInvoice->pending_sats,
                    'pending_count' => (int) $pendingInvoice->pending_count,
                ]);
            }
        }

        $networkNames = array_unique(array_merge(
            array_keys($balances),
            $reservedByNetwork->keys()->all(),
            $pendingByNetwork->keys()->all()
        ));

        $networks = [];
        $totalBalanceSats = 0;
        $totalReservedSats = 0;
        $totalPendingSats = 0;

        foreach ($networkNames as $networkName) {
            $balanceSats = (int) ($balances[$networkName] ?? 0);

            $reserved = $reservedByNetwork->get($networkName);
            $reservedSats = (int) ($reserved->reserved_sats ?? 0);

            $pending = $pendingByNetwork->get($networkName);
            $pendingSats = (int) ($pending->pending_sats ?? 0);
            $pendingCount = (int) ($pending->pending_count ?? 0);

            $availableSats = max(0, $balanceSats - $reservedSats);

            $networks[$networkName] = [
                'network' => $networkName,

                'balance_sats' => $balanceSats,
                'balance_btc' => self::formatBtc($balanceSats),

                'reserved_sats' => $reservedSats,
                'reserved_btc' => self::formatBtc($reservedSats),

                'available_sats' => $availableSats,
                'available_btc' => self::formatBtc($availableSats),

                'pending_deposits_sats' => $pendingSats,
                'pending_deposits_btc' => self::formatBtc($pendingSats),
                'pending_deposit_count' => $pendingCount,
            ];

            $totalBalanceSats += $balanceSats;
            $totalReservedSats += $reservedSats;
            $totalPendingSats += $pendingSats;
        }

        $totalAvailableSats = max(
            0,
            $totalBalanceSats - $totalReservedSats
        );

        return [
            'asset' => 'BTC',

            'total_balance_sats' => $totalBalanceSats,
            'total_balance_btc' => self::formatBtc($totalBalanceSats),

            'reserved_balance_sats' => $totalReservedSats,
            'reserved_balance_btc' => self::formatBtc($totalReservedSats),

            'available_balance_sats' => $totalAvailableSats,
            'available_balance_btc' => self::formatBtc($totalAvailableSats),

            'pending_deposits_sats' => $totalPendingSats,
            'pending_deposits_btc' => self::formatBtc($totalPendingSats),

            'networks' => $networks,
        ];
    }

    public function getTransactionHistory(
        User $user,
        ?string $network = null,
        int $perPage = 15
    ): LengthAwarePaginator {
        $perPage = max(1, min($perPage, 100));

        return BitcoinTransaction::query()
            ->where('user_id', $user->getKey())
            ->when(
                $network !== null,
                fn ($query) => $query->where('network', $network)
            )
            ->with(['wallet', 'walletAddress', 'ledgerTransaction'])
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public static function formatBtc(int $satoshis): string
    {
        $negative = $satoshis < 0;
        $absolute = abs($satoshis);

        $whole = intdiv($absolute, 100_000_000);
        $fraction = $absolute % 100_000_000;

        return ($negative ? '-' : '')
            . $whole
            . '.'
            . str_pad((string) $fraction, 8, '0', STR_PAD_LEFT);
    }
}