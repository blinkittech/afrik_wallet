<?php

namespace App\Middleware\Payments\Collections;

use App\Models\BitcoinCollectionSession;
use App\Models\BitcoinCollectionLink;
use App\Models\User;
use App\Services\Bitcoin\DeveloperPaymentRequestAddressService;
use App\Middleware\Contracts\Nodes\BitcoinNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class BitcoinCollectionSessionService
{
    public function __construct(
        private readonly BitcoinCollectionQuoteService $quotes,
        private readonly DeveloperPaymentRequestAddressService $addresses,
        private readonly BitcoinNode $bitcoin,
        private readonly BitcoinCollectionDeveloperAccessService $developerAccess,
    ) {}

    public function create(
        User $owner,
        string $source,
        string $network,
        string $amount,
        string $currency,
        string $idempotencyKey,
        ?string $reference = null,
        ?string $description = null,
        ?int $developerAppId = null,
        int $expiresInMinutes = 30,
        ?int $collectionLinkId = null,
        ?int $developerApiKeyId = null,
    ): BitcoinCollectionSession {
        if (! in_array($source, ['personal', 'payment_link', 'woocommerce'], true)) {
            throw new UnprocessableEntityHttpException('Unsupported collection source.');
        }
        if (! in_array($network, ['main', 'testnet4'], true)) {
            throw new UnprocessableEntityHttpException('Unsupported Bitcoin network.');
        }
        if ($source !== 'woocommerce' && $network !== 'main') {
            throw new UnprocessableEntityHttpException('Personal collections and payment links are available on mainnet only.');
        }
        if ($source === 'payment_link' && $collectionLinkId === null) {
            throw new UnprocessableEntityHttpException('A fixed-amount collection link is required.');
        }
        if ($expiresInMinutes !== 30) {
            throw new UnprocessableEntityHttpException('Bitcoin collection quote windows are fixed at 30 minutes.');
        }
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $idempotencyKey)) {
            throw new UnprocessableEntityHttpException('A valid Idempotency-Key is required.');
        }

        $developerAppId = $source === 'woocommerce' ? $developerAppId : null;
        if ($source === 'woocommerce') {
            if ($developerApiKeyId === null) {
                throw new UnprocessableEntityHttpException('A developer API key is required for WooCommerce collections.');
            }

            $apiKey = $this->developerAccess->authorize($owner, $developerApiKeyId, $network, $developerAppId);
            $developerAppId = (int) $apiKey->developer_app_id;
        } elseif ($developerApiKeyId !== null || $developerAppId !== null) {
            throw new UnprocessableEntityHttpException('Developer credentials are only valid for WooCommerce collections.');
        }

        $requestHash = hash('sha256', json_encode([
            'source' => $source,
            'network' => $network,
            'amount' => trim($amount),
            'currency' => strtoupper(trim($currency)),
            'reference' => $reference,
            'description' => $description,
            'expires_in_minutes' => $expiresInMinutes,
            'developer_app_id' => $developerAppId,
            'developer_api_key_id' => $developerApiKeyId,
            'collection_link_id' => $collectionLinkId,
        ], JSON_THROW_ON_ERROR));

        $existing = BitcoinCollectionSession::query()
            ->where('owner_user_id', $owner->getKey())
            ->where('network', $network)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            if (! hash_equals((string) $existing->request_hash, $requestHash)) {
                throw new ConflictHttpException('This Idempotency-Key has already been used with different collection details.');
            }
            return $existing->load(['walletAddress']);
        }

        // Price lookup happens only for a new idempotency key. A retry returns
        // the original immutable quote even if market prices have moved.
        $quote = $this->quotes->quote($amount, $currency);

        return DB::transaction(function () use ($owner, $source, $network, $idempotencyKey, $reference, $description, $developerAppId, $developerApiKeyId, $expiresInMinutes, $collectionLinkId, $quote, $requestHash) {
            User::query()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();

            $existing = BitcoinCollectionSession::query()
                ->where('owner_user_id', $owner->getKey())
                ->where('network', $network)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if (! hash_equals((string) $existing->request_hash, $requestHash)) {
                    throw new ConflictHttpException('This Idempotency-Key has already been used with different collection details.');
                }
                return $existing->load(['walletAddress']);
            }

            if ($source === 'payment_link') {
                $link = BitcoinCollectionLink::query()
                    ->whereKey($collectionLinkId)
                    ->where('owner_user_id', $owner->getKey())
                    ->where('status', BitcoinCollectionLink::STATUS_ACTIVE)
                    ->lockForUpdate()
                    ->first();
                if (! $link || $link->network !== $network
                    || $link->currency !== $quote['currency']
                    || (int) $link->amount_minor !== (int) $quote['requested_amount_minor']) {
                    throw new UnprocessableEntityHttpException('The fixed-amount collection link is unavailable or no longer matches this request.');
                }
            }

            if ($reference !== null && trim($reference) !== '') {
                $duplicate = BitcoinCollectionSession::query()
                    ->where('owner_user_id', $owner->getKey())
                    ->where('network', $network)
                    ->where('reference', trim($reference))
                    ->exists();
                if ($duplicate) {
                    throw new ConflictHttpException('A collection with this reference already exists.');
                }
            }

            $uuid = (string) Str::uuid();
            $address = method_exists($this->bitcoin, 'withNetwork')
                ? $this->bitcoin->withNetwork($network, fn () => $this->addresses->createFor($owner, $network, $uuid, $developerAppId))
                : $this->addresses->createFor($owner, $network, $uuid, $developerAppId);

            $session = BitcoinCollectionSession::query()->create([
                'uuid' => $uuid,
                'owner_user_id' => $owner->getKey(),
                'developer_app_id' => $developerAppId,
                'developer_api_key_id' => $developerApiKeyId,
                'collection_link_id' => $collectionLinkId,
                'wallet_id' => $address->wallet_id,
                'wallet_address_id' => $address->id,
                'network' => $network,
                'source' => $source,
                'reference' => $reference !== null ? trim($reference) : null,
                'description' => $description !== null ? trim($description) : null,
                'currency' => $quote['currency'],
                'requested_amount_minor' => $quote['requested_amount_minor'],
                'fee_amount_minor' => $quote['fee_amount_minor'],
                'total_amount_minor' => $quote['total_amount_minor'],
                'currency_exponent' => $quote['currency_exponent'],
                'fiat_rate_milli' => $quote['fiat_rate_milli'],
                'fiat_rate_source' => $quote['fiat_rate_source'],
                'fiat_rate_retrieved_at' => $quote['fiat_rate_retrieved_at'],
                'btc_price_retrieved_at' => $quote['btc_price_retrieved_at'],
                'btc_usd_rate' => $quote['btc_usd_rate'],
                'requested_amount_sats' => $quote['requested_amount_sats'],
                'fee_amount_sats' => $quote['fee_amount_sats'],
                'total_amount_sats' => $quote['total_amount_sats'],
                'fee_rate_bps' => $quote['fee_rate_bps'],
                'status' => BitcoinCollectionSession::STATUS_PENDING,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'expires_at' => now()->addMinutes($expiresInMinutes),
            ]);

            return $session->load(['walletAddress']);
        }, 3);
    }
}
