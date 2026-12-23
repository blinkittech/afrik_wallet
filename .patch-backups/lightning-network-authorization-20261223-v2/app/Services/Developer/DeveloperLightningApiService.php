<?php

namespace App\Services\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperLightningApiRequest;
use App\Models\LightningPayment;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\BitcoinBalanceService;
use App\Services\Lightning\LightningWalletService;
use App\Middleware\Providers\Adapters\Lnd\LndNodeAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use RuntimeException;
use Throwable;

class DeveloperLightningApiService
{
    public function __construct(
        private readonly LightningWalletService $lightning,
        private readonly BitcoinBalanceService $balances,
        private readonly ActivityLogger $activityLogger,
        private readonly LndNodeAdapter $lndProfiles,
    ) {}

    public function assertAccess(User $user, DeveloperApiKey $apiKey): void
    {
        // Reject a cross-network credential before inspecting node readiness or
        // touching either LND profile. The key's stored network binding is
        // authoritative, never the process-wide bitcoin.network/lightning.network
        // defaults. In particular, a Testnet4 key must never fall through to
        // the Mainnet LND profile.
        $requiredLightningNetwork = $this->assertNetworkBinding($apiKey);

        $bitcoinNetwork = (string) $apiKey->network;
        $bitcoinProfileName = $bitcoinNetwork === 'main' ? 'main' : $bitcoinNetwork;
        $bitcoinProfile = config('bitcoin.networks.' . $bitcoinProfileName);
        $profile = config('bitcoin.lightning_profiles.' . $requiredLightningNetwork);
        if (! is_array($bitcoinProfile) || ! (bool) ($bitcoinProfile['enabled'] ?? false)
            || ! is_array($profile) || ! (bool) ($profile['enabled'] ?? false)
            || (string) ($profile['network'] ?? '') !== $requiredLightningNetwork) {
            throw new HttpException(
                403,
                'This API key is not authorized for the configured Bitcoin and Lightning network combination.'
            );
        }

        if ((string) $apiKey->user_id !== (string) $user->getKey()) {
            throw new HttpException(
                403,
                'The API key does not belong to this account.'
            );
        }

        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->where('status', DeveloperAccount::STATUS_ACTIVE)
            ->first();

        if (! $account) {
            throw new HttpException(
                403,
                'An active Developer Mode account is required.'
            );
        }

        if ($requiredLightningNetwork === 'mainnet' && ! $account->canUseLiveApi()) {
            throw new HttpException(
                403,
                'Approved live API access is required for Lightning mainnet operations.'
            );
        }
    }

    /**
     * Validate and resolve the immutable Bitcoin/Lightning network pair
     * assigned to a developer API key.
     */
    private function assertNetworkBinding(DeveloperApiKey $apiKey): string
    {
        $bitcoinNetwork = (string) $apiKey->network;
        $requiredLightningNetwork = match ($bitcoinNetwork) {
            'main' => 'mainnet',
            'testnet4' => 'testnet4',
            default => '',
        };

        $storedLightningNetwork = trim((string) $apiKey->lightning_network);
        $boundLightningNetwork = $storedLightningNetwork !== ''
            ? $storedLightningNetwork
            : $this->legacyLightningNetwork($bitcoinNetwork);

        if ($requiredLightningNetwork === '' || $boundLightningNetwork !== $requiredLightningNetwork) {
            throw new HttpException(
                403,
                'This API key is not authorized for the configured Bitcoin and Lightning network combination.'
            );
        }

        return $requiredLightningNetwork;
    }

    /** Resolve the immutable Lightning network assigned to a developer key. */
    private function lightningNetworkForApiKey(DeveloperApiKey $apiKey): string
    {
        return $this->assertNetworkBinding($apiKey);
    }

    /** Run a developer Lightning operation with the API key's immutable network binding. */
    private function forApiKey(DeveloperApiKey $apiKey, callable $callback): mixed
    {
        $network = (string) $apiKey->network;
        $profileName = $this->lightningNetworkForApiKey($apiKey);

        $bitcoinProfile = config('bitcoin.networks.' . ($network === 'main' ? 'main' : $network));
        $lightningProfile = config('bitcoin.lightning_profiles.' . $profileName);
        if (! is_array($bitcoinProfile) || ! (bool) ($bitcoinProfile['enabled'] ?? false)) {
            throw new RuntimeException('The Bitcoin RPC profile assigned to this API key is disabled.');
        }
        if (! is_array($lightningProfile)
            || ! (bool) ($lightningProfile['enabled'] ?? false)
            || (string) ($lightningProfile['network'] ?? '') !== $profileName) {
            throw new RuntimeException('The Lightning profile assigned to this API key is disabled or misconfigured.');
        }

        $previousNetwork = config('bitcoin.network');
        $previousBitcoinEnabled = config('bitcoin.enabled');
        config(['bitcoin.network' => $network, 'bitcoin.enabled' => true]);
        try {
            return $this->lndProfiles->withNetwork($profileName, $callback);
        } finally {
            config(['bitcoin.network' => $previousNetwork, 'bitcoin.enabled' => $previousBitcoinEnabled]);
        }
    }

    private function legacyLightningNetwork(string $bitcoinNetwork): string
    {
        return match ($bitcoinNetwork) {
            'main' => 'mainnet',
            'testnet' => 'testnet3',
            default => $bitcoinNetwork,
        };
    }

    public function status(DeveloperApiKey $apiKey): array
    {
        return $this->forApiKey($apiKey, fn (): array => [
            'enabled' => (bool) config('bitcoin.lightning.enabled'),
            'ready' => $this->lightning->isReady(),
            'network' => (string) config('bitcoin.lightning.network'),
            'max_invoice_sats' => (int) config('bitcoin.lightning.max_invoice_sats', 100000000),
            'max_payment_sats' => (int) config('bitcoin.lightning.max_payment_sats', 100000000),
            'max_payment_fee_sats' => (int) config('bitcoin.lightning.max_payment_fee_sats', 5000),
        ]);
    }

    public function balance(User $user, DeveloperApiKey $apiKey): array
    {
        return $this->forApiKey($apiKey, fn () => $this->balances->getSummary(
            $user,
            (string) config('bitcoin.lightning.network')
        ));
    }

    public function createInvoice(
        User $user,
        DeveloperApiKey $apiKey,
        int $amountSats,
        string $memo,
        string $idempotencyKey,
        Request $request
    ): LightningPayment {
        $profile = config('bitcoin.lightning_profiles.' . $this->lightningNetworkForApiKey($apiKey));
        $maximum = (int) ($profile['max_invoice_sats'] ?? 100000000);
        if ($amountSats < 1 || $amountSats > $maximum) {
            throw ValidationException::withMessages([
                'amount_sats' => 'The invoice amount must be within AFRIK Lightning invoice limits.',
            ]);
        }

        $memo = trim($memo);
        if (mb_strlen($memo) > 120) {
            throw ValidationException::withMessages(['memo' => 'The memo cannot exceed 120 characters.']);
        }

        $requestHash = hash('sha256', json_encode([
            'amount_sats' => $amountSats,
            'memo' => $memo,
        ], JSON_THROW_ON_ERROR));

        [$claim, $existingPayment] = $this->claim(
            $user, $apiKey, 'receive_invoice', $idempotencyKey, $requestHash
        );

        if ($existingPayment) {
            $claim->forceFill([
                'status' => in_array($existingPayment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true)
                    ? DeveloperLightningApiRequest::STATUS_UNKNOWN
                    : DeveloperLightningApiRequest::STATUS_READY,
                'lightning_payment_id' => $existingPayment->id,
                'failure_code' => in_array($existingPayment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true) ? $claim->failure_code : null,
            ])->save();
            return $existingPayment;
        }

        try {
            // Include an opaque internal reference in the invoice memo. If the
            // LND response is lost, the claim remains UNKNOWN and is never blindly
            // repeated, preventing duplicate invoices from an API retry.
            $invoiceMemo = 'AFRIK API ' . $claim->reference;
            if ($memo !== '') {
                $invoiceMemo .= ' ' . $memo;
            }

            $payment = $this->forApiKey($apiKey, fn () => $this->lightning->createReceiveInvoice(
                $user,
                $amountSats,
                $invoiceMemo,
                ['source' => 'developer_api', 'developer_api' => [
                    'developer_account_id' => $claim->developer_account_id,
                    'api_key_id' => $apiKey->id,
                'developer_app_id' => $apiKey->developer_app_id,
                    'request_id' => $claim->reference,
                    'operation' => 'receive_invoice',
                ]],
                $claim->reference
            ));

            $invoiceUnresolved = in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true);
            $claim->forceFill([
                'status' => $invoiceUnresolved
                    ? DeveloperLightningApiRequest::STATUS_UNKNOWN
                    : DeveloperLightningApiRequest::STATUS_READY,
                'lightning_payment_id' => $payment->id,
                'failure_code' => $invoiceUnresolved ? $claim->failure_code : null,
            ])->save();

            $this->activityLogger->log(
                $invoiceUnresolved ? 'developer.lightning.invoice_creation_unknown' : 'developer.lightning.invoice_created',
                $user,
                $invoiceUnresolved
                    ? 'A Developer API Lightning invoice is awaiting reconciliation.'
                    : 'A Lightning receive invoice was created through the Developer API.',
                [
                    'reference' => $payment->reference,
                    'payment_hash' => $payment->payment_hash,
                    'amount_sats' => $payment->amount_sats,
                    'network' => $payment->network,
                    'api_key_id' => $apiKey->id,
                'developer_app_id' => $apiKey->developer_app_id,
                    'idempotency_reference' => $claim->reference,
                ],
                $request
            );

            return $payment->refresh();
        } catch (ValidationException $exception) {
            $claim->forceFill([
                'status' => DeveloperLightningApiRequest::STATUS_FAILED,
                'failure_code' => 'invoice_validation_failed',
            ])->save();
            throw $exception;
        } catch (Throwable $exception) {
            $recovered = LightningPayment::query()
                ->where('user_id', $user->getKey())
                ->where('network', $this->lightningNetworkForApiKey($apiKey))
                ->where('direction', LightningPayment::DIRECTION_INCOMING)
                ->where('metadata->developer_api->request_id', $claim->reference)
                ->first();

            if ($recovered) {
                $claim->forceFill([
                    'status' => in_array($recovered->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true)
                        ? DeveloperLightningApiRequest::STATUS_UNKNOWN
                        : DeveloperLightningApiRequest::STATUS_READY,
                    'lightning_payment_id' => $recovered->id,
                    'failure_code' => in_array($recovered->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true) ? $claim->failure_code : null,
                ])->save();
                report($exception);
                return $recovered;
            }

            $claim->forceFill([
                'status' => DeveloperLightningApiRequest::STATUS_UNKNOWN,
                'failure_code' => 'invoice_creation_outcome_unknown',
            ])->save();
            report($exception);
            throw new RuntimeException(
                'The invoice creation result is uncertain. Check the request reference before creating another invoice. Do not submit a new key until this request is reconciled.',
                0,
                $exception
            );
        }
    }

    public function preparePayment(
        User $user,
        DeveloperApiKey $apiKey,
        string $paymentRequest,
        string $idempotencyKey,
        Request $request
    ): LightningPayment {
        $paymentRequest = trim($paymentRequest);
        $requestHash = hash('sha256', $paymentRequest);

        [$claim, $existingPayment] = $this->claim(
            $user, $apiKey, 'send_payment', $idempotencyKey, $requestHash
        );

        if ($existingPayment) {
            return $existingPayment;
        }

        try {
            $payment = $this->forApiKey($apiKey, fn () => $this->lightning->prepareOutgoing(
                $user,
                $paymentRequest,
                ['developer_api' => [
                    'developer_account_id' => $claim->developer_account_id,
                    'api_key_id' => $apiKey->id,
                    'developer_app_id' => $apiKey->developer_app_id,
                    'request_id' => $claim->reference,
                    'operation' => 'send_payment',
                ]],
                $claim->reference
            ));

            $claim->forceFill([
                'status' => DeveloperLightningApiRequest::STATUS_READY,
                'lightning_payment_id' => $payment->id,
            ])->save();

            $this->activityLogger->log(
                'developer.lightning.payment_prepared',
                $user,
                'A Lightning payment was prepared through the Developer API and awaits 2FA authorization.',
                [
                    'reference' => $payment->reference,
                    'payment_hash' => $payment->payment_hash,
                    'amount_sats' => $payment->amount_sats,
                    'fee_limit_sats' => $payment->fee_limit_sats,
                    'network' => $payment->network,
                    'api_key_id' => $apiKey->id,
                'developer_app_id' => $apiKey->developer_app_id,
                ],
                $request
            );

            return $payment->refresh();
        } catch (Throwable $exception) {
            // Preparing a payment never sends it to LND. If the service created
            // the local record before an ancillary operation failed, recover it.
            $payment = LightningPayment::query()
                ->where('user_id', $user->getKey())
                ->where('network', $this->lightningNetworkForApiKey($apiKey))
                ->where('direction', LightningPayment::DIRECTION_OUTGOING)
                ->where(function ($query) use ($claim) {
                    $query->where('idempotency_key', $claim->reference)
                        ->orWhere('metadata->developer_api->request_id', $claim->reference);
                })
                ->first();

            if ($payment) {
                $claim->forceFill([
                    'status' => DeveloperLightningApiRequest::STATUS_READY,
                    'lightning_payment_id' => $payment->id,
                ])->save();
                return $payment;
            }

            $claim->forceFill([
                'status' => DeveloperLightningApiRequest::STATUS_FAILED,
                'failure_code' => 'payment_preparation_failed',
            ])->save();
            throw $exception;
        }
    }

    public function authorizePayment(
        User $user,
        DeveloperApiKey $apiKey,
        int $paymentId,
        string $code,
        Request $request
    ): LightningPayment {
        $payment = $this->ownedPayment($user, $apiKey, $paymentId);
        if ($payment->direction !== LightningPayment::DIRECTION_OUTGOING) {
            throw ValidationException::withMessages(['payment' => 'Only outgoing Lightning payments can be authorized.']);
        }

        // Retries after submission return the existing state. They never call
        // LND sendPayment a second time.
        if ($payment->status !== LightningPayment::STATUS_PENDING_2FA) {
            return $payment;
        }

        $updated = $this->forApiKey($apiKey, fn () => $this->lightning->authorizeAndSend($user, $payment->id, $code, $request));

        $this->activityLogger->log(
            'developer.lightning.payment_authorization_requested',
            $user,
            'A Lightning payment authorization was submitted through the Developer API.',
            [
                'reference' => $updated->reference,
                'status' => $updated->status,
                'payment_hash' => $updated->payment_hash,
                'api_key_id' => $apiKey->id,
                'developer_app_id' => $apiKey->developer_app_id,
            ],
            $request
        );

        return $updated;
    }

    public function cancelPayment(User $user, DeveloperApiKey $apiKey, int $paymentId, Request $request): LightningPayment
    {
        $payment = $this->ownedPayment($user, $apiKey, $paymentId);
        if ($payment->direction !== LightningPayment::DIRECTION_OUTGOING) {
            throw ValidationException::withMessages(['payment' => 'Only outgoing Lightning payments can be cancelled here.']);
        }

        return $this->forApiKey($apiKey, fn () => $this->lightning->cancelOutgoingPayment($user, $payment->id, $request));
    }

    public function payment(User $user, DeveloperApiKey $apiKey, int $paymentId, bool $refresh = true): LightningPayment
    {
        $payment = $this->ownedPayment($user, $apiKey, $paymentId);

        if (! $refresh) {
            return $payment;
        }

        if ($payment->direction === LightningPayment::DIRECTION_INCOMING
            && in_array($payment->status, [
                LightningPayment::STATUS_PENDING,
                LightningPayment::STATUS_SUCCEEDED,
                LightningPayment::STATUS_EXPIRED,
                LightningPayment::STATUS_CANCELLED,
            ], true)
            && ! $payment->ledger_posted_at) {
            return $this->forApiKey($apiKey, fn () => $this->lightning->refreshIncomingInvoice($user, $payment->id));
        }

        if ($payment->direction === LightningPayment::DIRECTION_OUTGOING
            && in_array($payment->status, [
                LightningPayment::STATUS_IN_FLIGHT,
                LightningPayment::STATUS_UNKNOWN,
                LightningPayment::STATUS_SUCCEEDED,
            ], true)
            && ! $payment->ledger_posted_at) {
            return $this->forApiKey($apiKey, fn () => $this->lightning->refreshOutgoingPayment($user, $payment->id));
        }

        return $payment;
    }

    public function cancelInvoice(User $user, DeveloperApiKey $apiKey, int $paymentId, Request $request): LightningPayment
    {
        $payment = $this->ownedPayment($user, $apiKey, $paymentId);
        if ($payment->direction !== LightningPayment::DIRECTION_INCOMING) {
            throw ValidationException::withMessages(['payment' => 'Only incoming Lightning invoices can be cancelled.']);
        }

        return $this->forApiKey($apiKey, fn () => $this->lightning->cancelReceiveInvoice($user, $payment->id, $request));
    }

    public function requestStatus(User $user, DeveloperApiKey $apiKey, string $reference): DeveloperLightningApiRequest
    {
        return DB::transaction(function () use ($user, $apiKey, $reference): DeveloperLightningApiRequest {
            $record = DeveloperLightningApiRequest::query()
                ->where('user_id', $user->getKey())
                ->where('developer_app_id', $apiKey->developer_app_id)
                ->where('network', $apiKey->network)
                ->where('reference', $reference)
                ->lockForUpdate()
                ->firstOrFail();

            $payment = $record->lightning_payment_id
                ? LightningPayment::query()->whereKey($record->lightning_payment_id)
                    ->where('user_id', $user->getKey())
                    ->where('network', $this->lightningNetworkForApiKey($apiKey))
                    ->first()
                : null;

            if (! $payment) {
                $direction = $record->operation === 'receive_invoice'
                    ? LightningPayment::DIRECTION_INCOMING
                    : LightningPayment::DIRECTION_OUTGOING;

                $payment = $this->scopePaymentsToApp(LightningPayment::query(), $apiKey)
                    ->where('user_id', $user->getKey())
                    ->where('network', $this->lightningNetworkForApiKey($apiKey))
                    ->where('direction', $direction)
                    ->where('metadata->developer_api->request_id', $record->reference)
                    ->first();
            }

            if ($payment) {
                $record->forceFill([
                    'status' => in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true)
                        ? DeveloperLightningApiRequest::STATUS_UNKNOWN
                        : DeveloperLightningApiRequest::STATUS_READY,
                    'lightning_payment_id' => $payment->id,
                    'failure_code' => in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true) ? $record->failure_code : null,
                ])->save();
            }

            return $record->fresh();
        }, 3);
    }

    public function listPayments(User $user, DeveloperApiKey $apiKey, array $filters, int $perPage = 20)
    {
        return $this->scopePaymentsToApp(LightningPayment::query(), $apiKey)
            ->where('user_id', $user->getKey())
            ->where('network', $this->lightningNetworkForApiKey($apiKey))
            ->when(isset($filters['direction']), fn ($query) => $query->where('direction', $filters['direction']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $perPage)));
    }

    private function claim(
        User $user,
        DeveloperApiKey $apiKey,
        string $operation,
        string $idempotencyKey,
        string $requestHash
    ): array {
        return DB::transaction(function () use ($user, $apiKey, $operation, $idempotencyKey, $requestHash): array {
            $account = DeveloperAccount::query()
                ->where('user_id', $user->getKey())
                ->where('status', DeveloperAccount::STATUS_ACTIVE)
                ->lockForUpdate()
                ->firstOrFail();

            $idempotencyHash = hash('sha256', $idempotencyKey);
            $existing = DeveloperLightningApiRequest::query()
                ->where('developer_account_id', $account->id)
                ->where('developer_app_id', $apiKey->developer_app_id)
                ->where('network', $apiKey->network)
                ->where('operation', $operation)
                ->where('idempotency_hash', $idempotencyHash)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new ConflictHttpException('This Idempotency-Key has already been used with different Lightning request details.');
                }

                if ($existing->lightning_payment_id) {
                    $payment = LightningPayment::query()
                        ->where('user_id', $user->getKey())
                        ->where('network', $this->lightningNetworkForApiKey($apiKey))
                        ->whereKey($existing->lightning_payment_id)
                        ->first();
                    if ($payment) {
                        return [$existing, $payment];
                    }
                }

                // Recover a payment created just before the process stopped,
                // when the request claim had not yet stored its payment ID.
                $direction = $operation === 'send_payment'
                    ? LightningPayment::DIRECTION_OUTGOING
                    : LightningPayment::DIRECTION_INCOMING;
                $payment = LightningPayment::query()
                    ->where('user_id', $user->getKey())
                    ->where('network', $this->lightningNetworkForApiKey($apiKey))
                    ->where('direction', $direction)
                    ->where(function ($query) use ($existing) {
                        $query->where('idempotency_key', $existing->reference)
                            ->orWhere('metadata->developer_api->request_id', $existing->reference);
                    })
                    ->first();
                if ($payment) {
                    $unknown = in_array($payment->status, [LightningPayment::STATUS_CREATING, LightningPayment::STATUS_UNKNOWN], true);
                    $existing->forceFill([
                        'status' => $unknown ? DeveloperLightningApiRequest::STATUS_UNKNOWN : DeveloperLightningApiRequest::STATUS_READY,
                        'lightning_payment_id' => $payment->id,
                        'failure_code' => $unknown ? $existing->failure_code : null,
                    ])->save();
                    return [$existing->fresh(), $payment];
                }

                throw new ConflictHttpException(
                    'This Lightning request is already recorded but its result is not yet available. Do not submit it again with a different Idempotency-Key. Contact support if this state persists.'
                );
            }

            $claim = DeveloperLightningApiRequest::query()->create([
                'developer_account_id' => $account->id,
                'developer_app_id' => $apiKey->developer_app_id,
                'network' => $apiKey->network,
                'user_id' => $user->getKey(),
                'api_key_id' => $apiKey->id,
                'operation' => $operation,
                'idempotency_hash' => $idempotencyHash,
                'request_hash' => $requestHash,
                'reference' => (string) Str::uuid(),
                'status' => DeveloperLightningApiRequest::STATUS_INITIATING,
            ]);

            return [$claim, null];
        }, 3);
    }



    private function scopePaymentsToApp($query, DeveloperApiKey $apiKey)
    {
        if ($apiKey->developer_app_id !== null) {
            return $query->where('metadata->developer_api->developer_app_id', $apiKey->developer_app_id);
        }

        // Legacy keys are scoped to the owning developer account and network.
        // App-level metadata filtering applies only to app-scoped credentials.
        return $query;
    }

    private function ownedPayment(User $user, DeveloperApiKey $apiKey, int $paymentId): LightningPayment
    {
        return $this->scopePaymentsToApp(LightningPayment::query(), $apiKey)
            ->where('user_id', $user->getKey())
            ->where('network', $this->lightningNetworkForApiKey($apiKey))
            ->whereKey($paymentId)
            ->firstOrFail();
    }


}
