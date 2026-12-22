<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Payouts\BtcLocalFiatQuoteService;
use App\Middleware\Payments\Payouts\CanonicalPayoutAuthorizationService;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperAccount;
use App\Models\PayoutTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Developer API access to the canonical, provider-neutral local-fiat payout lifecycle. */
final class DeveloperLocalPayoutsController extends Controller
{
    public function corridors(\App\Middleware\Capabilities\PayoutMarketRegistry $markets): JsonResponse
    {
        $corridors = (bool) config('services.fiat_payouts.enabled', false) ? $markets->corridors() : [];
        return response()->json(['success' => true, 'data' => ['corridors' => $corridors, 'available' => $corridors !== []]]);
    }

    public function quote(Request $request, BtcLocalFiatQuoteService $quotes): JsonResponse
    {
        /** @var DeveloperApiKey $key */
        $key = $request->attributes->get('developer_api_key');
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'payout_rail' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'operator' => ['nullable', 'string', 'max:64'],
            'recipient_reference' => ['nullable', 'string', 'max:160'],
            'recipient_details' => ['nullable', 'array'],
            'recipient_details.*' => ['nullable', 'string', 'max:256'],
            'amount_mode' => ['required', 'string', 'max:3'],
            'amount' => ['required', 'string', 'max:30'],
            'wallet_source' => ['sometimes', Rule::in(['onchain', 'lightning'])],
        ]);

        $clientKey = trim((string) $request->header('Idempotency-Key', ''));
        if (strlen($clientKey) < 8 || strlen($clientKey) > 120 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $clientKey)) {
            return $this->error('invalid_idempotency_key', 'Provide an Idempotency-Key header containing 8 to 120 valid characters.', 400);
        }

        $walletSource = $data['wallet_source'] ?? 'onchain';
        $expectedNetwork = $walletSource === 'lightning'
            ? (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network))
            : (string) $key->network;
        // Enforce the live approval boundary before checking node availability.
        // A testnet-bound key attempting to select Mainnet Lightning must receive
        // the compliance denial, not an infrastructure availability response.
        if ($walletSource === 'lightning' && $expectedNetwork === 'mainnet'
            && ! $request->user()->developerAccount?->canUseLiveApi()) {
            return $this->error('live_access_not_approved', 'Mainnet Lightning access requires approved developer live access.', 403);
        }

        $networkError = $this->networkConfigurationError($request, $key, $walletSource);
        if ($networkError !== null) {
            return $networkError;
        }

        $payload = [
            'country_code' => strtoupper($data['country_code']),
            'currency_code' => strtoupper($data['currency_code']),
            'payout_rail' => strtolower($data['payout_rail']),
            'operator' => strtoupper(trim((string) ($data['operator'] ?? ''))),
            'recipient_reference' => isset($data['recipient_reference']) ? trim($data['recipient_reference']) : null,
            'recipient_details' => $data['recipient_details'] ?? [],
            'amount_mode' => strtoupper($data['amount_mode']),
            'amount' => trim($data['amount']),
            'wallet_source' => $walletSource,
        ];
        $requestHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $scopedIdempotency = $this->scopedUuid($key, $clientKey);
        $existing = PayoutTransaction::query()->where('idempotency_key', $scopedIdempotency)->first();
        if ($existing) {
            if (! $this->visibleToKey($existing, $request->user()->getKey(), $key)
                || ($existing->metadata['user_api']['request_hash'] ?? null) !== $requestHash) {
                return $this->error('idempotency_conflict', 'This Idempotency-Key has already been used with different payout details.', 409);
            }
            return response()->json(['success' => true, 'data' => $this->present($existing)]);
        }

        try {
            $payout = $this->withNetworkContext($key, $walletSource, function () use (
                $quotes, $request, $payload, $requestHash, $key, $clientKey, $scopedIdempotency
            ) {
                return $quotes->createCanonicalForCorridor(
                    $request->user(), $payload['country_code'], $payload['currency_code'],
                    $payload['payout_rail'], $payload['operator'], $payload['recipient_reference'],
                    $payload['recipient_details'], $payload['amount_mode'], $payload['amount'],
                    $payload['wallet_source'],
                    [
                        'source' => 'developer_api_v1',
                        'user_api' => ['request_hash' => $requestHash],
                        'developer_api' => [
                            'developer_app_id' => $key->developer_app_id,
                            'api_key_id' => $key->id,
                            'developer_account_id' => $request->user()->developerAccount?->getKey(),
                            'client_idempotency_hash' => hash('sha256', $clientKey),
                        ],
                    ],
                    $scopedIdempotency
                );
            });

            return response()->json([
                'success' => true,
                'message' => 'Quote created. Authorize it with the account authenticator before provider submission.',
                'data' => $this->present($payout),
            ], $payout->wasRecentlyCreated ? 201 : 200);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            $duplicate = PayoutTransaction::query()->where('idempotency_key', $scopedIdempotency)->first();
            if ($duplicate && $this->visibleToKey($duplicate, $request->user()->getKey(), $key)
                && ($duplicate->metadata['user_api']['request_hash'] ?? null) === $requestHash) {
                return response()->json(['success' => true, 'data' => $this->present($duplicate)]);
            }
            if ($duplicate) {
                return $this->error('idempotency_conflict', 'This Idempotency-Key cannot be reused.', 409);
            }
            report($exception);
            return $this->error('local_payout_quote_unavailable', 'The local-fiat payout quote could not be confirmed. Retry only with the same Idempotency-Key.', 503);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('local_payout_quote_unavailable', 'The local-fiat payout quote is temporarily unavailable. Retry only with the same Idempotency-Key.', 503);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', Rule::in([
                PayoutTransaction::STATUS_QUOTED, PayoutTransaction::STATUS_PENDING_2FA,
                PayoutTransaction::STATUS_PROCESSING, PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_SETTLED, PayoutTransaction::STATUS_FAILED,
                PayoutTransaction::STATUS_EXPIRED, PayoutTransaction::STATUS_AWAITING_PAYMENT,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH, PayoutTransaction::STATUS_FUNDING_REVIEW,
                PayoutTransaction::STATUS_COMPLIANCE_REVIEW,
            ])],
            'country_code' => ['sometimes', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'payout_rail' => ['sometimes', 'string', 'max:40', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $key = $request->attributes->get('developer_api_key');
        $query = $this->visibleQuery($request->user()->getKey(), $key)->whereNull('legacy_btc_mobile_money_payout_id');
        if (isset($filters['status'])) $query->where('status', $filters['status']);
        if (isset($filters['country_code'])) $query->where('country_code', strtoupper($filters['country_code']));
        if (isset($filters['currency_code'])) $query->where('currency_code', strtoupper($filters['currency_code']));
        if (isset($filters['payout_rail'])) $query->where('payout_rail', strtolower($filters['payout_rail']));
        $items = $query->latest('id')->paginate((int) ($filters['per_page'] ?? 20));
        return response()->json(['success' => true, 'data' => $items->through(fn (PayoutTransaction $item) => $this->present($item))]);
    }

    public function show(Request $request, int $payout): JsonResponse
    {
        $key = $request->attributes->get('developer_api_key');
        $item = $this->visibleQuery($request->user()->getKey(), $key)
            ->whereNull('legacy_btc_mobile_money_payout_id')->whereKey($payout)->first();
        if (! $item) return $this->error('local_payout_not_found', 'The local-fiat payout was not found.', 404);
        return response()->json(['success' => true, 'data' => $this->present($item)]);
    }

    public function authorize(Request $request, int $payout, CanonicalPayoutAuthorizationService $authorization): JsonResponse
    {
        $key = $request->attributes->get('developer_api_key');
        $item = $this->visibleQuery($request->user()->getKey(), $key)
            ->whereNull('legacy_btc_mobile_money_payout_id')->whereKey($payout)->first();
        if (! $item) return $this->error('local_payout_not_found', 'The local-fiat payout was not found.', 404);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $rateKey = 'developer-local-payout-2fa:' . $key->id . ':' . $item->id . ':' . hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['success' => false, 'error' => ['code' => 'authorization_rate_limited', 'message' => 'Too many authorization attempts. Try again later.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }
        $networkError = $this->networkConfigurationError($request, $key, (string) $item->wallet_source);
        if ($networkError !== null) {
            return $networkError;
        }

        try {
            $updated = $this->withNetworkContext($key, (string) $item->wallet_source,
                fn () => $authorization->authorize($request->user(), (int) $item->id, $data['code'])
            );
            RateLimiter::clear($rateKey);
            $status = in_array($updated->status, [
                PayoutTransaction::STATUS_PROCESSING, PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_COMPLIANCE_REVIEW, PayoutTransaction::STATUS_FUNDING_REVIEW,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH, PayoutTransaction::STATUS_AWAITING_PAYMENT,
            ], true) ? 202 : 200;
            return response()->json(['success' => true, 'data' => $this->present($updated)], $status);
        } catch (ValidationException $exception) {
            $messages = collect($exception->errors())->flatten();
            if ($messages->contains(fn ($message) => str_contains(strtolower((string) $message), 'authenticator code'))) {
                RateLimiter::hit($rateKey, 300);
            }
            report($exception);
            return $this->error('local_payout_quote_unavailable', 'The local-fiat payout quote could not be confirmed. Retry only with the same Idempotency-Key.', 503);
        } catch (Throwable $exception) {
            report($exception);
            return $this->error('local_payout_authorization_unavailable', 'The payout authorization outcome could not be confirmed. Read the payout status before retrying.', 503);
        }
    }

    private function visibleQuery(string $userId, DeveloperApiKey $key)
    {
        $query = PayoutTransaction::query()->where('user_id', $userId);
        if ($key->developer_app_id !== null) {
            $query->where('metadata->developer_api->developer_app_id', $key->developer_app_id);
        } else {
            $query->where('metadata->developer_api->api_key_id', $key->id);
        }
        $account = DeveloperAccount::query()->where('user_id', $userId)->first();
        $lightningNetwork = (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network));
        $expectedLightningNetwork = $this->expectedLightningNetwork((string) $key->network);
        $canReadLightning = $expectedLightningNetwork !== ''
            && hash_equals($expectedLightningNetwork, $lightningNetwork)
            && ($expectedLightningNetwork !== 'mainnet' || (bool) $account?->canUseLiveApi());
        return $query->where(function ($q) use ($key, $lightningNetwork, $canReadLightning): void {
            $q->where(function ($onchain) use ($key): void {
                $onchain->where('wallet_source', 'onchain')->where('network', $key->network);
            });
            if ($canReadLightning) {
                $q->orWhere(function ($lightning) use ($lightningNetwork): void {
                    $lightning->where('wallet_source', 'lightning')->where('network', $lightningNetwork);
                });
            }
        });
    }

    private function visibleToKey(PayoutTransaction $payout, string $userId, DeveloperApiKey $key): bool
    {
        $account = DeveloperAccount::query()->where('user_id', $userId)->first();
        $lightningNetwork = (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network));
        $expectedLightningNetwork = $this->expectedLightningNetwork((string) $key->network);
        $lightningAllowed = $expectedLightningNetwork !== ''
            && hash_equals($expectedLightningNetwork, $lightningNetwork)
            && ($expectedLightningNetwork !== 'mainnet' || (bool) $account?->canUseLiveApi());
        return (string) $payout->user_id === $userId
            && ($key->developer_app_id !== null
                ? (int) data_get($payout->metadata, 'developer_api.developer_app_id') === (int) $key->developer_app_id
                : (int) data_get($payout->metadata, 'developer_api.api_key_id') === (int) $key->id)
            && (($payout->wallet_source === 'lightning' && $lightningAllowed
                    && $payout->network === $lightningNetwork)
                || ($payout->wallet_source === 'onchain' && $payout->network === $key->network));
    }

    private function scopedUuid(DeveloperApiKey $key, string $clientKey): string
    {
        $scope = $key->developer_app_id !== null ? 'app:' . $key->developer_app_id : 'key:' . $key->id;
        $hex = substr(hash('sha256', $key->user_id . '|' . $scope . '|' . $clientKey), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    private function expectedLightningNetwork(string $bitcoinNetwork): string
    {
        return match ($bitcoinNetwork) {
            'main' => 'mainnet',
            'testnet4' => 'testnet4',
            default => '',
        };
    }

    private function networkConfigurationError(Request $request, DeveloperApiKey $key, string $walletSource): ?JsonResponse
    {
        if (! in_array((string) $key->network, ['main', 'testnet4'], true)) {
            return $this->error('unsupported_key_network', 'This API key is bound to an unsupported Bitcoin network.', 403);
        }
        if (! (bool) config('bitcoin.networks.' . $key->network . '.enabled', false)) {
            return $this->error('wallet_network_unavailable', 'The Bitcoin network assigned to this API key is not enabled.', 403);
        }

        if ($walletSource === 'onchain') {
            return null;
        }

        $expected = $this->expectedLightningNetwork((string) $key->network);
        $bound = (string) ($key->lightning_network ?: $this->legacyLightningNetwork((string) $key->network));
        if ($expected === '' || ! hash_equals($expected, $bound)) {
            return $this->error('lightning_network_mismatch', 'This API key is not bound to the Lightning network corresponding to its Bitcoin environment.', 403);
        }
        if ($expected === 'mainnet' && ! $request->user()->developerAccount?->canUseLiveApi()) {
            return $this->error('live_access_not_approved', 'Mainnet Lightning access requires approved developer live access.', 403);
        }
        if (! (bool) config('bitcoin.lightning_profiles.' . $expected . '.enabled', false)) {
            return $this->error('wallet_network_unavailable', 'The Lightning network assigned to this API key is not enabled.', 403);
        }

        return null;
    }

    /** Run payout quote/authorization with the exact key-bound node profile. */
    private function withNetworkContext(DeveloperApiKey $key, string $walletSource, callable $callback): mixed
    {
        $network = (string) $key->network;
        $previousBitcoinNetwork = config('bitcoin.network');
        $previousBitcoinEnabled = config('bitcoin.enabled');

        config([
            'bitcoin.network' => $network,
            'bitcoin.enabled' => (bool) config('bitcoin.networks.' . $network . '.enabled', false),
        ]);

        try {
            if ($walletSource === 'lightning') {
                $profileName = $this->expectedLightningNetwork($network);
                return app(\App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter::class)
                    ->withNetwork($profileName, $callback);
            }

            return $callback();
        } finally {
            config([
                'bitcoin.network' => $previousBitcoinNetwork,
                'bitcoin.enabled' => $previousBitcoinEnabled,
            ]);
        }
    }

    private function legacyLightningNetwork(string $network): string
    {
        return match ($network) {
            'main' => 'mainnet', 'testnet' => 'testnet3', default => $network,
        };
    }

    private function present(PayoutTransaction $payout): array
    {
        return [
            'id' => (int) $payout->id, 'reference' => $payout->reference,
            'country_code' => $payout->country_code, 'currency_code' => $payout->currency_code,
            'currency_name' => $payout->metadata['currency_name'] ?? $payout->currency_code,
            'currency_minor_unit_exponent' => (int) ($payout->metadata['currency_minor_unit_exponent'] ?? 0),
            'payout_rail' => $payout->payout_rail, 'operator' => $payout->operator,
            'recipient_reference' => $payout->recipient_reference, 'recipient_details' => $payout->recipient_details,
            'wallet_source' => $payout->wallet_source, 'network' => $payout->network,
            'amount_sats' => (int) $payout->amount_sats,
            'gross_amount_minor' => (int) $payout->gross_amount_minor,
            'recipient_amount_minor' => (int) $payout->recipient_amount_minor,
            'provider_fee_minor' => (int) $payout->provider_fee_minor,
            'platform_fee_minor' => (int) $payout->platform_fee_minor,
            'status' => $payout->status, 'provider' => $payout->provider,
            'provider_status' => $payout->provider_status,
            'quote_expires_at' => $payout->quote_expires_at?->toIso8601String(),
            'authorized_at' => $payout->authorized_at?->toIso8601String(),
            'settled_at' => $payout->settled_at?->toIso8601String(),
            'refunded_at' => $payout->refunded_at?->toIso8601String(),
            'ledger_posted' => $payout->ledger_posted_at !== null,
            'failure_reason' => $payout->failure_reason,
            'created_at' => $payout->created_at?->toIso8601String(),
            'updated_at' => $payout->updated_at?->toIso8601String(),
        ];
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
