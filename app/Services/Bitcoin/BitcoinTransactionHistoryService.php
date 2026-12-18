<?php

namespace App\Services\Bitcoin;

use App\Models\User;
use App\Models\DeveloperApiKey;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BitcoinTransactionHistoryService
{
    /**
     * Build one normalized query from deposits, Bitcoin withdrawals and BTC-to-fiat payouts.
     *
     * This does not create duplicate financial records. It only combines
     * the existing Bitcoin ledger and payout records for display.
     */
    private function query(User $user, ?string $network = null, ?DeveloperApiKey $apiKey = null): Builder
    {
        $deposits = DB::table('bitcoin_transactions')
            ->where('user_id', $user->getKey())
            ->when($network !== null, function ($query) use ($network) {
                $query->where('network', $network);
            })
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                $query->whereExists(function ($sub) use ($apiKey) {
                    $sub->selectRaw('1')->from('wallet_addresses')
                        ->whereColumn('wallet_addresses.id', 'bitcoin_transactions.wallet_address_id');
                    if ($apiKey->developer_app_id !== null) $sub->where('wallet_addresses.developer_app_id', $apiKey->developer_app_id);
                    else $sub->whereNull('wallet_addresses.developer_app_id');
                });
            })
            ->select([
                'id',
                DB::raw("'deposit' as type"),
                DB::raw('txid as reference'),
                'network',
                'amount_sats',
                DB::raw('0 as fee_sats'),
                DB::raw("
                    CASE
                        WHEN credited_at IS NOT NULL THEN 'credited'
                        ELSE status
                    END as status
                "),
                'txid',
                'confirmations',
                DB::raw('COALESCE(detected_at, created_at) as occurred_at'),
                'confirmed_at',
                'credited_at',
                'created_at',
                DB::raw('NULL::bigint as local_fee_minor'),
            ]);

        $withdrawals = DB::table('bitcoin_payouts')
            ->where('user_id', $user->getKey())
            ->when($network !== null, function ($query) use ($network) {
                $query->where('network', $network);
            })
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                if ($apiKey->developer_app_id !== null) $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
                else $query->where('metadata->developer_api->api_key_id', $apiKey->id);
            })
            ->select([
                'id',
                DB::raw("'withdrawal' as type"),
                DB::raw('reference as reference'),
                'network',
                'amount_sats',
                'fee_sats',
                'status',
                'txid',
                'confirmations',
                DB::raw('created_at as occurred_at'),
                'confirmed_at',
                DB::raw('NULL as credited_at'),
                'created_at',
                DB::raw('NULL::bigint as local_fee_minor'),
            ]);

        $mobileMoney = DB::table('btc_mobile_money_payouts')
            ->where('user_id', $user->getKey())
            ->when($network !== null, function ($query) use ($network) {
                $query->where('network', $network);
            })
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                if ($apiKey->developer_app_id !== null) $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
                else $query->where('metadata->developer_api->api_key_id', $apiKey->id);
            })
            ->select([
                'id',
                DB::raw("'mobile_money' as type"),
                DB::raw('reference as reference'),
                'network',
                'amount_sats',
                DB::raw('0::bigint as fee_sats'),
                'status',
                DB::raw('NULL::varchar as txid'),
                DB::raw('0::integer as confirmations'),
                DB::raw('created_at as occurred_at'),
                'settled_at as confirmed_at',
                'ledger_posted_at as credited_at',
                'created_at',
                DB::raw('(provider_fee_xaf + platform_fee_xaf) as local_fee_minor'),
                DB::raw("'XAF' as currency_code"),
                DB::raw('payout_xaf as local_amount_minor'),
                'operator',
                'recipient_phone',
            ]);

        $deposits = $deposits->addSelect([
            DB::raw("'BTC' as currency_code"),
            DB::raw('NULL::bigint as local_amount_minor'),
            DB::raw('NULL::varchar as operator'),
            DB::raw('NULL::varchar as recipient_phone'),
        ]);

        $withdrawals = $withdrawals->addSelect([
            DB::raw("'BTC' as currency_code"),
            DB::raw('NULL::bigint as local_amount_minor'),
            DB::raw('NULL::varchar as operator'),
            DB::raw('NULL::varchar as recipient_phone'),
        ]);

        $lightningReceives = DB::table('lightning_payments')
            ->where('user_id', $user->getKey())->where('direction', 'incoming')
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                if ($apiKey->developer_app_id !== null) $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
                else $query->where('metadata->developer_api->api_key_id', $apiKey->id);
            })
            ->select([
                'id', DB::raw("'lightning_receive' as type"), 'reference', 'network',
                'amount_sats', DB::raw('0::bigint as fee_sats'), 'status',
                DB::raw('NULL::varchar as txid'), DB::raw('0::integer as confirmations'),
                DB::raw('created_at as occurred_at'), 'settled_at as confirmed_at',
                'ledger_posted_at as credited_at', 'created_at', DB::raw('NULL::bigint as local_fee_minor'),
                DB::raw("'BTC' as currency_code"), DB::raw('NULL::bigint as local_amount_minor'),
                DB::raw('NULL::varchar as operator'), DB::raw('NULL::varchar as recipient_phone'),
            ]);

        $lightningSends = DB::table('lightning_payments')
            ->where('user_id', $user->getKey())->where('direction', 'outgoing')
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                if ($apiKey->developer_app_id !== null) $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
                else $query->where('metadata->developer_api->api_key_id', $apiKey->id);
            })
            ->select([
                'id', DB::raw("'lightning_send' as type"), 'reference', 'network',
                'amount_sats', 'fee_sats', 'status', DB::raw('NULL::varchar as txid'),
                DB::raw('0::integer as confirmations'), DB::raw('created_at as occurred_at'),
                'settled_at as confirmed_at', 'ledger_posted_at as credited_at', 'created_at',
                DB::raw('NULL::bigint as local_fee_minor'), DB::raw("'BTC' as currency_code"),
                DB::raw('NULL::bigint as local_amount_minor'), DB::raw('NULL::varchar as operator'),
                DB::raw('NULL::varchar as recipient_phone'),
            ]);

        // Provider-neutral middleware payouts are included as local-fiat
        // activity. Legacy shadow rows are excluded here because their
        // original btc_mobile_money_payouts records are already represented
        // by the mobile_money branch above.
        $canonicalPayouts = DB::table('payout_transactions')
            ->where('user_id', $user->getKey())
            ->whereNull('legacy_btc_mobile_money_payout_id')
            ->when($network !== null, fn ($query) => $query->where('network', $network))
            ->when($apiKey !== null, function ($query) use ($apiKey) {
                if ($apiKey->developer_app_id !== null) {
                    $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
                } else {
                    $query->where('metadata->developer_api->api_key_id', $apiKey->id);
                }
            })
            ->select([
                'id',
                DB::raw("'local_payout' as type"),
                'reference',
                'network',
                'amount_sats',
                DB::raw('0::bigint as fee_sats'),
                'status',
                DB::raw('NULL::varchar as txid'),
                DB::raw('0::integer as confirmations'),
                DB::raw('created_at as occurred_at'),
                'settled_at as confirmed_at',
                'ledger_posted_at as credited_at',
                'created_at',
                DB::raw('(provider_fee_minor + platform_fee_minor) as local_fee_minor'),
                'currency_code',
                DB::raw('recipient_amount_minor as local_amount_minor'),
                'operator',
                DB::raw('recipient_reference as recipient_phone'),
            ]);

        $combined = $deposits->unionAll($withdrawals)->unionAll($mobileMoney)
            ->unionAll($lightningReceives)->unionAll($lightningSends)
            ->unionAll($canonicalPayouts);

        return DB::query()->fromSub($combined, 'transactions');
    }

    /**
     * Paginated history for the signed-in user.
     */
    public function paginate(
        User $user,
        ?string $network = null,
        array $filters = [],
        int $perPage = 15,
        ?DeveloperApiKey $apiKey = null
    ): LengthAwarePaginator {
        $perPage = max(1, min($perPage, 100));

        return $this->query($user, $network, $apiKey)
            ->when(
                in_array($filters['type'] ?? null, ['deposit', 'withdrawal', 'mobile_money', 'local_payout', 'lightning_receive', 'lightning_send'], true),
                fn (Builder $query) => $query->where('type', $filters['type'])
            )
            ->when(
                ! empty($filters['status']),
                fn (Builder $query) => $query->where('status', $filters['status'])
            )
            ->when(
                ! empty($filters['search']),
                function (Builder $query) use ($filters) {
                    $search = trim($filters['search']);

                    $query->where(function (Builder $subQuery) use ($search) {
                        $subQuery
                            ->where('reference', 'like', '%' . $search . '%')
                            ->orWhere('txid', 'like', '%' . $search . '%');
                    });
                }
            )
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Recent transactions for the wallet overview.
     */
    public function latest(
        User $user,
        ?string $network = null,
        int $limit = 5
    ): Collection {
        return $this->query($user, $network)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 50)))
            ->get();
    }
}