<?php

namespace App\Services\Developer;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\DeveloperPaymentRequest;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Bitcoin\DeveloperPaymentRequestAddressService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ForbiddenHttpException;
use RuntimeException;

class DeveloperPaymentRequestService
{
    public function __construct(
        private readonly DeveloperPaymentRequestAddressService $addressService,
        private readonly ActivityLogger $activityLogger
    ) {}

    public function create(
        User $user,
        DeveloperApiKey $apiKey,
        array $attributes,
        string $idempotencyKey
    ): DeveloperPaymentRequest {
        $network = $apiKey->network;

        if ($network !== config('bitcoin.network')) {
            throw new RuntimeException(
                'The API key network does not match AFRIK configuration.'
            );
        }

        $amountSats = (int) $attributes['amount_sats'];

        if ($amountSats < 1) {
            throw new RuntimeException(
                'The payment amount must be at least one satoshi.'
            );
        }

        $expiresInMinutes = (int) ($attributes['expires_in_minutes'] ?? 30);

        if ($expiresInMinutes < 5 || $expiresInMinutes > 1440) {
            throw new RuntimeException(
                'Payment request expiry must be between 5 and 1440 minutes.'
            );
        }

        $reference = isset($attributes['reference'])
            ? trim((string) $attributes['reference'])
            : null;

        $description = isset($attributes['description'])
            ? trim((string) $attributes['description'])
            : null;

        $requestData = [
            'amount_sats' => $amountSats,
            'reference' => $reference !== '' ? $reference : null,
            'description' => $description !== '' ? $description : null,
            'expires_in_minutes' => $expiresInMinutes,
        ];

        $requestHash = hash(
            'sha256',
            json_encode($requestData, JSON_THROW_ON_ERROR)
        );

        return DB::transaction(function () use (
            $user,
            $apiKey,
            $network,
            $idempotencyKey,
            $requestHash,
            $requestData
        ) {
            $account = DeveloperAccount::query()
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $account || $account->status !== 'active') {
                throw new ForbiddenHttpException(
                    'An active Developer Mode account is required.'
                );
            }

            // An idempotency key can only represent one request payload.
            $existing = DeveloperPaymentRequest::query()
                ->where('developer_account_id', $account->id)
                ->where('developer_app_id', $apiKey->developer_app_id)
                ->where('network', $network)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if (! hash_equals(
                    (string) $existing->request_hash,
                    $requestHash
                )) {
                    throw new ConflictHttpException(
                        'This Idempotency-Key has already been used with different payment request details.'
                    );
                }

                return $existing->load([
                    'wallet',
                    'walletAddress',
                ]);
            }

            // A supplied merchant reference must be unique per developer
            // account and network. The database unique index is authoritative.
            if ($requestData['reference'] !== null) {
                $referenceExists = DeveloperPaymentRequest::query()
                    ->where('developer_account_id', $account->id)
                    ->where('developer_app_id', $apiKey->developer_app_id)
                    ->where('network', $network)
                    ->where('reference', $requestData['reference'])
                    ->exists();

                if ($referenceExists) {
                    throw new ConflictHttpException(
                        'A payment request with this reference already exists.'
                    );
                }
            }

            $uuid = (string) Str::uuid();

            // Generate a dedicated address before persisting the request.
            $walletAddress = $this->addressService->createFor(
                $user,
                $network,
                $uuid,
                $apiKey->developer_app_id
            );

            $paymentRequest = DeveloperPaymentRequest::query()->create([
                'uuid' => $uuid,
                'developer_account_id' => $account->id,
                'developer_app_id' => $apiKey->developer_app_id,
                'user_id' => $user->getKey(),
                'wallet_id' => $walletAddress->wallet_id,
                'wallet_address_id' => $walletAddress->id,
                'network' => $network,
                'amount_sats' => $requestData['amount_sats'],
                'reference' => $requestData['reference'],
                'description' => $requestData['description'],
                'status' => DeveloperPaymentRequest::STATUS_PENDING,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'expires_at' => now()->addMinutes(
                    $requestData['expires_in_minutes']
                ),
            ]);

            $this->activityLogger->log(
                'developer.payment_request.created',
                $user,
                'A Bitcoin payment request was created through the Developer API.',
                [
                    'payment_request_id' => $paymentRequest->id,
                    'payment_request_uuid' => $paymentRequest->uuid,
                    'wallet_id' => $paymentRequest->wallet_id,
                    'wallet_address_id' => $walletAddress->id,
                    'network' => $network,
                    'amount_sats' => $paymentRequest->amount_sats,
                    'reference' => $paymentRequest->reference,
                    'expires_at' => $paymentRequest->expires_at?->toIso8601String(),
                ]
            );

            return $paymentRequest->load([
                'wallet',
                'walletAddress',
            ]);
        });
    }
}
