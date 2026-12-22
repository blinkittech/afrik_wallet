<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinCustomerCustodyWalletService;
use App\Services\Security\TwoFactorService;
use App\Middleware\Pricing\BitcoinUsdMarketPriceService;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Services\Bitcoin\BitcoinDepositAddressService;
use App\Services\Bitcoin\BitcoinTransactionHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class UserWalletController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $network = config('bitcoin.network', 'testnet4');
        $wallet = Wallet::query()->where('user_id', $user->getKey())->where('asset', 'BTC')->where('network', $network)->first();
        $address = $wallet?->activeAddress()->latest('id')->first();
        return response()->json(['success' => true, 'data' => [
            'network' => $network,
            'customer_xpub_enabled' => (bool) config('bitcoin.customer_wallets.enabled', false),
            'lightning_network' => config('bitcoin.lightning.network'),
            'wallet' => $wallet ? [
                'id' => $wallet->id, 'asset' => $wallet->asset, 'network' => $wallet->network,
                'status' => $wallet->status, 'receiving_address' => $address?->address,
                'created_at' => $wallet->created_at?->toISOString(),
            ] : null,
        ]]);
    }

    public function balance(
        Request $request,
        BitcoinBalanceService $balances,
        BitcoinUsdMarketPriceService $marketPrice
    ): JsonResponse {
        $summary = $balances->getSummary($request->user(), config('bitcoin.network', 'testnet4'));
        $market = $marketPrice->getBtcUsd();

        if (is_array($market) && is_numeric($market['rate'] ?? null) && (float) $market['rate'] > 0) {
            $btcUsd = (float) $market['rate'];
            $toUsdCents = static fn (int $sats): int => (int) round(($sats / 100000000) * $btcUsd * 100);

            $summary['fiat_valuation'] = [
                'currency' => 'USD',
                'btc_usd_rate' => number_format($btcUsd, 2, '.', ''),
                'total_balance_minor' => $toUsdCents((int) ($summary['total_balance_sats'] ?? 0)),
                'available_balance_minor' => $toUsdCents((int) ($summary['available_balance_sats'] ?? 0)),
                'reserved_balance_minor' => $toUsdCents((int) ($summary['reserved_balance_sats'] ?? 0)),
                'pending_deposits_minor' => $toUsdCents((int) ($summary['pending_deposits_sats'] ?? 0)),
                'source' => 'bitcoin_market_price',
                'retrieved_at' => $market['retrieved_at'] ?? null,
                'is_stale' => (bool) ($market['is_stale'] ?? false),
            ];
        } else {
            $summary['fiat_valuation'] = [
                'currency' => 'USD',
                'available' => false,
                'message' => 'USD valuation is temporarily unavailable.',
            ];
        }

        return response()->json(['success' => true, 'data' => $summary]);
    }

    public function address(Request $request, BitcoinDepositAddressService $addresses): JsonResponse
    {
        try {
            $address = $addresses->getOrCreateAddress($request->user());
            return response()->json(['success' => true, 'data' => [
                'address' => $address->address, 'network' => $address->network,
                'address_type' => $address->address_type, 'status' => $address->status,
                'confirmations_required' => max(1, (int) config('bitcoin.deposit_confirmations', 1)),
            ]]);
        } catch (Throwable $e) {
            Log::warning('User API could not generate a Bitcoin receiving address.', ['user_id' => $request->user()->getKey(), 'exception' => $e::class]);
            return response()->json(['success' => false, 'error' => ['code' => 'receiving_address_unavailable', 'message' => 'A receiving address is temporarily unavailable.']], 503);
        }
    }

    /**
     * Reveal the customer's account-level BIP84 xpub only after a fresh,
     * replay-protected authenticator challenge.
     */
    public function xpub(
        Request $request,
        BitcoinCustomerCustodyWalletService $custody,
        BitcoinDepositAddressService $addresses,
        TwoFactorService $twoFactor,
        ActivityLogger $activity
    ): JsonResponse {
        if (! (bool) config('bitcoin.customer_wallets.enabled', false)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'customer_wallet_xpub_unavailable',
                    'message' => 'Customer wallet public-key access is not enabled yet.',
                ],
            ], 503);
        }

        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled() || ! $user->two_factor_secret) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'two_factor_required',
                    'message' => 'Enable authenticator-based two-factor authentication before viewing your wallet public key.',
                ],
            ], 403);
        }

        $rateKey = 'customer-wallet-xpub:'.$user->getKey().'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'xpub_rate_limited',
                    'message' => 'Too many public-key reveal attempts. Try again later.',
                ],
            ], 429)->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }

        $network = (string) config('bitcoin.network', 'testnet4');
        $wallet = Wallet::query()->firstOrCreate(
            [
                'user_id' => $user->getKey(),
                'asset' => 'BTC',
                'network' => $network,
            ],
            ['status' => 'active']
        );

        try {
            $wallet = $custody->ensureProvisioned($wallet);
        } catch (Throwable $exception) {
            Log::warning('Customer Bitcoin xpub provisioning failed.', [
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->getKey(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'customer_wallet_unavailable',
                    'message' => 'Your wallet public key is temporarily unavailable.',
                ],
            ], 503);
        }

        $result = DB::transaction(function () use ($user, $data, $twoFactor): array {
            $locked = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->hasTwoFactorEnabled() || ! $locked->two_factor_secret) {
                return ['status' => 'two_factor_required'];
            }

            $step = $twoFactor->verifyCodeAndGetTimeStep(
                $locked->two_factor_secret,
                $data['code']
            );

            if ($step === null) {
                return ['status' => 'invalid'];
            }

            if (
                $locked->two_factor_last_used_at_step !== null
                && $step <= (int) $locked->two_factor_last_used_at_step
            ) {
                return ['status' => 'replayed'];
            }

            $locked->forceFill([
                'two_factor_last_used_at_step' => $step,
            ])->save();

            return ['status' => 'success', 'time_step' => $step];
        }, 3);

        if ($result['status'] !== 'success') {
            RateLimiter::hit($rateKey, 300);

            $status = $result['status'] === 'two_factor_required' ? 403 : 422;
            $code = match ($result['status']) {
                'two_factor_required' => 'two_factor_required',
                'replayed' => 'two_factor_code_replayed',
                default => 'invalid_two_factor_code',
            };

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => $code,
                    'message' => $result['status'] === 'replayed'
                        ? 'This authenticator code has already been used. Wait for a new code.'
                        : ($result['status'] === 'two_factor_required'
                            ? 'Enable authenticator-based two-factor authentication first.'
                            : 'The authenticator code is invalid.'),
                ],
            ], $status);
        }

        RateLimiter::clear($rateKey);

        try {
            // Ensure the displayed receiving address is derived from this
            // customer's new account xpub, not from the legacy shared wallet.
            $receivingAddress = $addresses->getOrCreateAddress($user);
            $wallet->refresh();
        } catch (Throwable $exception) {
            Log::warning('Customer Bitcoin address could not be generated for xpub reveal.', [
                'user_id' => $user->getKey(),
                'wallet_id' => $wallet->getKey(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'customer_wallet_address_unavailable',
                    'message' => 'Your customer-specific receiving address is temporarily unavailable.',
                ],
            ], 503);
        }

        $activity->log(
            'bitcoin.wallet_xpub_revealed',
            $user,
            'The customer revealed their Bitcoin account extended public key after a fresh authenticator challenge.',
            [
                'wallet_id' => $wallet->getKey(),
                'network' => $wallet->network,
                'derivation_path' => $wallet->network === 'main'
                    ? "m/84'/0'/0'"
                    : "m/84'/1'/0'",
            ],
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Your extended public key was revealed. Keep it private because it can expose your wallet activity.',
            'data' => [
                'xpub' => $wallet->account_xpub,
                'receiving_address' => $receivingAddress->address,
                'network' => $wallet->network,
                'derivation_path' => $wallet->network === 'main'
                    ? "m/84'/0'/0'"
                    : "m/84'/1'/0'",
                'revealed_at' => now()->toISOString(),
            ],
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function transactions(Request $request, BitcoinTransactionHistoryService $history): JsonResponse
    {
        $perPage = min(50, max(1, (int) $request->query('per_page', 20)));
        $paginator = $history->paginate(
            $request->user(),
            config('bitcoin.network', 'testnet4'),
            $request->only(['type', 'status', 'search']),
            $perPage
        );
        return response()->json(['success' => true, 'data' => $paginator]);
    }
}
