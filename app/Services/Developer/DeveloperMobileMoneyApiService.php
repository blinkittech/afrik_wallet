<?php

namespace App\Services\Developer;

use App\Models\BtcMobileMoneyPayout;
use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperMobileMoneyApiRequest;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Payments\Payouts\BtcMobileMoneyTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class DeveloperMobileMoneyApiService
{
    public function __construct(
        private readonly BtcLocalFiatQuoteService $quotes,
        private readonly BtcMobileMoneyTransferService $transfers,
        private readonly ActivityLogger $activity,
    ) {}

    public function assertAccess(User $user, DeveloperApiKey $key): void
    {
        $network = (string) config('bitcoin.network', '');
        if ($network === '' || $key->network !== $network || (string) $key->user_id !== (string) $user->getKey()) {
            throw new AccessDeniedHttpException('The API key is not authorized for the configured Bitcoin network.');
        }

        $expectedLightningNetwork = match ((string) $key->network) {
            'main' => 'mainnet',
            'testnet4' => 'testnet4',
            default => '',
        };
        $boundLightningNetwork = (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network));
        if ($expectedLightningNetwork === '' || ! hash_equals($expectedLightningNetwork, $boundLightningNetwork)) {
            throw new AccessDeniedHttpException('The API key Lightning binding does not match its Bitcoin network.');
        }

        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->where('status', DeveloperAccount::STATUS_ACTIVE)->first();
        if (! $account) {
            throw new AccessDeniedHttpException('An active Developer Mode account is required.');
        }
        if ($network === 'main' && ! $account->canUseLiveApi()) {
            throw new AccessDeniedHttpException('Approved live API access is required for Mobile Money payouts.');
        }
    }

    public function createQuote(User $user, DeveloperApiKey $key, array $data, string $idempotencyKey, Request $request): BtcMobileMoneyPayout
    {
        $this->assertAccess($user, $key);
        $this->assertProviderEnabled();
        if (($data['funding_source'] ?? 'internal') !== 'internal') {
            throw ValidationException::withMessages(['funding_source' => 'Developer API Mobile Money payouts currently support internal AFRIK wallet balances only.']);
        }
        $walletSource = (string) ($data['wallet_source'] ?? 'onchain');
        $expectedNetwork = $walletSource === 'lightning'
            ? (string) config('bitcoin.lightning.network', '')
            : (string) config('bitcoin.network', '');
        if ($walletSource === 'lightning' && $expectedNetwork === 'mainnet') {
            $account = DeveloperAccount::query()->where('user_id', $user->getKey())->first();
            if (! $account?->canUseLiveApi()) {
                throw new AccessDeniedHttpException('Approved live API access is required for mainnet Lightning-funded Mobile Money payouts.');
            }
        }
        $keySourceNetwork = $walletSource === 'lightning'
            ? (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network))
            : (string) $key->network;
        if ($expectedNetwork === '' || $expectedNetwork !== $keySourceNetwork) {
            throw new AccessDeniedHttpException('The selected wallet source does not match this API key environment.');
        }

        $operation = 'create_quote';
        $requestHash = hash('sha256', json_encode([
            'operator' => strtoupper((string) $data['operator']),
            'phone' => preg_replace('/[\s()+-]/', '', (string) $data['phone']),
            'amount_mode' => strtoupper((string) $data['amount_mode']),
            'amount' => (string) $data['amount'],
            'wallet_source' => $walletSource,
            'funding_source' => 'internal',
        ], JSON_THROW_ON_ERROR));

        [$claim, $existing] = $this->claim($user, $key, $operation, $idempotencyKey, $requestHash);
        if ($existing) {
            return $existing;
        }

        try {
            $payout = $this->quotes->create(
                $user,
                strtoupper((string) $data['operator']),
                (string) $data['phone'],
                strtoupper((string) $data['amount_mode']),
                (string) $data['amount'],
                $walletSource,
                'internal',
                ['developer_api' => [
                    'request_reference' => $claim->reference,
                    'developer_account_id' => (int) $claim->developer_account_id,
                    'api_key_id' => (int) $claim->api_key_id,
                    'developer_app_id' => $key->developer_app_id,
                    'request_hash' => (string) $claim->request_hash,
                ]]
            );
            $claim->forceFill([
                'status' => 'ready',
                'btc_mobile_money_payout_id' => $payout->id,
                'metadata' => ['payout_reference' => $payout->reference, 'network' => $payout->network],
            ])->save();
            $this->activity->log('developer.mobile_money.quote_created', $user,
                'A Cameroon Mobile Money payout quote was created through the Developer API.',
                ['payout_id' => $payout->id, 'reference' => $payout->reference, 'api_key_id' => $key->id], $request);
            return $payout;
        } catch (\Throwable $exception) {
            $claim->forceFill(['status' => 'failed', 'failure_code' => 'quote_creation_failed'])->save();
            throw $exception;
        }
    }

    public function authorize(User $user, DeveloperApiKey $key, int $payoutId, string $code, Request $request): BtcMobileMoneyPayout
    {
        $this->assertAccess($user, $key);
        $this->assertProviderEnabled();
        $payout = $this->visiblePayouts($user, $key)->where('funding_source', 'internal')->findOrFail($payoutId);
        return $this->transfers->authorizeAndSubmit($user, $payout->id, $code, $request);
    }

    public function show(User $user, DeveloperApiKey $key, int $id): BtcMobileMoneyPayout
    {
        return $this->visiblePayouts($user, $key)->findOrFail($id);
    }

    public function requestStatus(User $user, DeveloperApiKey $key, string $reference): DeveloperMobileMoneyApiRequest
    {
        return DB::transaction(function () use ($user, $key, $reference): DeveloperMobileMoneyApiRequest {
            $claim = DeveloperMobileMoneyApiRequest::query()->where('user_id', $user->getKey())
                ->where('developer_app_id', $key->developer_app_id)
                ->where('network', $key->network)
                ->where('reference', $reference)->lockForUpdate()->firstOrFail();
            if (! $claim->btc_mobile_money_payout_id) {
                $payout = BtcMobileMoneyPayout::query()->where('user_id', $user->getKey())
                    ->where('metadata->developer_api->request_reference', $claim->reference)->first();
                if ($payout) {
                    $claim->forceFill(['status' => 'ready', 'btc_mobile_money_payout_id' => $payout->id])->save();
                }
            }
            return $claim->fresh();
        }, 3);
    }

    public function list(User $user, DeveloperApiKey $key, array $filters, int $perPage = 20)
    {
        return $this->visiblePayouts($user, $key)->where('funding_source', 'internal')
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(max(1, min(100, $perPage)));
    }

    private function visiblePayouts(User $user, DeveloperApiKey $key)
    {
        $lightningNetwork = (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network));
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->first();
        $canReadLightningNetwork = $lightningNetwork !== 'mainnet' || (bool) $account?->canUseLiveApi();
        $query = BtcMobileMoneyPayout::query()->where('user_id', $user->getKey());
        if ($key->developer_app_id !== null) {
            $query->where('metadata->developer_api->developer_app_id', $key->developer_app_id);
        } else {
            $query->where('metadata->developer_api->api_key_id', $key->id);
        }
        return $query->where(function ($query) use ($key, $lightningNetwork, $canReadLightningNetwork): void {
                $query->where(function ($onchain) use ($key): void {
                    $onchain->where('wallet_source', 'onchain')->where('network', $key->network);
                });
                if ($canReadLightningNetwork) {
                    $query->orWhere(function ($lightning) use ($lightningNetwork): void {
                        $lightning->where('wallet_source', 'lightning')->where('network', $lightningNetwork);
                    });
                }
            });
    }

    private function legacyLightningNetwork(string $bitcoinNetwork): string
    {
        return match ($bitcoinNetwork) {
            'main' => 'mainnet',
            'testnet' => 'testnet3',
            default => $bitcoinNetwork,
        };
    }

    private function assertProviderEnabled(): void
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Middleware\Providers\Registry\PayoutProviderRegistry::defaultEnabled()) {
            throw new AccessDeniedHttpException('Cameroon Mobile Money payout creation is currently unavailable.');
        }
    }

    private function claim(User $user, DeveloperApiKey $key, string $operation, string $idempotencyKey, string $requestHash): array
    {
        return DB::transaction(function () use ($user, $key, $operation, $idempotencyKey, $requestHash): array {
            $account = DeveloperAccount::query()->where('user_id', $user->getKey())
                ->where('status', DeveloperAccount::STATUS_ACTIVE)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', $idempotencyKey);
            $claim = DeveloperMobileMoneyApiRequest::query()->where('developer_account_id', $account->id)
                ->where('developer_app_id', $key->developer_app_id)
                ->where('network', $key->network)
                ->where('operation', $operation)->where('idempotency_hash', $hash)->lockForUpdate()->first();
            if ($claim) {
                if (! hash_equals($claim->request_hash, $requestHash)) {
                    throw new ConflictHttpException('This Idempotency-Key was already used with different Mobile Money details.');
                }
                if ($claim->btc_mobile_money_payout_id) {
                    $payout = BtcMobileMoneyPayout::query()->where('user_id', $user->getKey())->find($claim->btc_mobile_money_payout_id);
                    if ($payout) return [$claim, $payout];
                }
                throw new ConflictHttpException('This Mobile Money request is still being processed or has an unknown outcome. Check its request reference and do not retry with a new key.');
            }
            $claim = DeveloperMobileMoneyApiRequest::query()->create([
                'developer_account_id' => $account->id, 'developer_app_id' => $key->developer_app_id, 'network' => $key->network, 'user_id' => $user->getKey(),
                'api_key_id' => $key->id, 'operation' => $operation,
                'idempotency_hash' => $hash, 'request_hash' => $requestHash,
                'reference' => (string) Str::uuid(), 'status' => 'initiating',
            ]);
            return [$claim, null];
        }, 3);
    }
}
