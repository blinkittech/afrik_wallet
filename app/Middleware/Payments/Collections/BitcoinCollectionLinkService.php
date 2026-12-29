<?php

namespace App\Middleware\Payments\Collections;

use App\Models\BitcoinCollectionLink;
use App\Models\BitcoinCollectionSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class BitcoinCollectionLinkService
{
    public function __construct(
        private readonly BitcoinCollectionQuoteService $quotes,
        private readonly BitcoinCollectionSessionService $sessions,
    ) {}

    public function create(User $owner, string $amount, string $currency, string $idempotencyKey, ?string $description = null): BitcoinCollectionLink
    {
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $idempotencyKey)) {
            throw new UnprocessableEntityHttpException('A valid Idempotency-Key is required.');
        }
        $normalized = $this->quotes->normalizeAmount($amount, $currency);
        $hash = hash('sha256', json_encode([
            'amount_minor' => $normalized['amount_minor'],
            'currency' => $normalized['currency'],
            'currency_exponent' => $normalized['currency_exponent'],
            'description' => $description,
            'network' => 'main',
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($owner, $normalized, $idempotencyKey, $description, $hash): BitcoinCollectionLink {
            User::query()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
            $existing = BitcoinCollectionLink::query()
                ->where('owner_user_id', $owner->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if (! hash_equals((string) $existing->request_hash, $hash)) {
                    throw new ConflictHttpException('This Idempotency-Key has already been used with different collection link details.');
                }
                return $existing;
            }

            $this->quotes->assertCurrencyRateAvailable($normalized['currency']);

            return BitcoinCollectionLink::query()->create([
                'uuid' => (string) Str::uuid(),
                'owner_user_id' => $owner->getKey(),
                'network' => 'main',
                'currency' => $normalized['currency'],
                'amount_minor' => $normalized['amount_minor'],
                'currency_exponent' => $normalized['currency_exponent'],
                'description' => $description,
                'status' => BitcoinCollectionLink::STATUS_ACTIVE,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $hash,
            ]);
        }, 3);
    }

    public function createSession(BitcoinCollectionLink $link, string $idempotencyKey): BitcoinCollectionSession
    {
        if ($link->status !== BitcoinCollectionLink::STATUS_ACTIVE) {
            throw new NotFoundHttpException('The collection link is unavailable.');
        }
        $amount = $this->formatMinor((int) $link->amount_minor, (int) $link->currency_exponent);
        return $this->sessions->create(
            $link->owner,
            'payment_link',
            'main',
            $amount,
            $link->currency,
            $idempotencyKey,
            null,
            $link->description,
            null,
            30,
            (int) $link->getKey(),
        );
    }

    public function findActive(string $uuid): BitcoinCollectionLink
    {
        $link = BitcoinCollectionLink::query()
            ->where('uuid', $uuid)
            ->where('status', BitcoinCollectionLink::STATUS_ACTIVE)
            ->first();
        if (! $link) {
            throw new NotFoundHttpException('The collection link is unavailable.');
        }
        return $link;
    }

    public function listForOwner(string $ownerUserId, int $limit = 100)
    {
        return BitcoinCollectionLink::query()
            ->where('owner_user_id', $ownerUserId)
            ->orderByDesc('created_at')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    public function disable(string $ownerUserId, string $uuid): BitcoinCollectionLink
    {
        return DB::transaction(function () use ($ownerUserId, $uuid): BitcoinCollectionLink {
            $link = BitcoinCollectionLink::query()
                ->where('owner_user_id', $ownerUserId)
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();
            if (! $link) {
                throw new NotFoundHttpException('The collection link could not be found.');
            }
            if ($link->status !== BitcoinCollectionLink::STATUS_DISABLED) {
                $link->forceFill(['status' => BitcoinCollectionLink::STATUS_DISABLED, 'disabled_at' => now()])->save();
            }
            return $link;
        }, 3);
    }

    private function formatMinor(int $minor, int $exponent): string
    {
        if ($exponent === 0) {
            return (string) $minor;
        }
        $factor = 10 ** $exponent;
        return intdiv($minor, $factor) . '.' . str_pad((string) ($minor % $factor), $exponent, '0', STR_PAD_LEFT);
    }
}
