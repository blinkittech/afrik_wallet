<?php

namespace App\Middleware\Compliance\Limits;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutLimitReservation;
use App\Models\PayoutTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Durable country/currency-scoped reservations for optional-KYC payout limits.
 * Caller must hold the customer's row lock for reserve(), serializing concurrent
 * authorizations for the same customer across all payout funding paths.
 */
class PayoutLimitReservationService
{
    public function reserve(User $user, BtcMobileMoneyPayout|PayoutTransaction $payout, string $country, string $currency, int $amount, int $single, int $daily, int $monthly): PayoutLimitReservation
    {
        if ($amount < 1 || $single < 1 || $daily < 1 || $monthly < 1) {
            throw ValidationException::withMessages(['compliance' => 'Valid payout amount and all unverified payout limits are required.']);
        }

        $canonical = $payout instanceof PayoutTransaction
            ? PayoutTransaction::query()->whereKey($payout->getKey())->lockForUpdate()->first()
            : PayoutTransaction::query()->where('legacy_btc_mobile_money_payout_id', $payout->getKey())->lockForUpdate()->first();
        if (! $canonical
            || (string) $canonical->user_id !== (string) $user->getKey()
            || strtoupper((string) $canonical->country_code) !== strtoupper($country)
            || strtoupper((string) $canonical->currency_code) !== strtoupper($currency)
            || (int) $canonical->recipient_amount_minor !== $amount) {
            throw new RuntimeException('Canonical payout owner, country, currency or recipient amount does not match the payout-limit reservation context.');
        }
        $legacyId = $payout instanceof BtcMobileMoneyPayout ? $payout->getKey() : $canonical->legacy_btc_mobile_money_payout_id;

        $existing = PayoutLimitReservation::query()
            ->where(function ($query) use ($legacyId, $canonical): void {
                $query->where('payout_transaction_id', $canonical->getKey());
                if ($legacyId !== null) {
                    $query->orWhere('payout_id', $legacyId);
                }
            })->lockForUpdate()->first();
        if ($existing) {
            if ($existing->status === PayoutLimitReservation::STATUS_RELEASED) {
                throw ValidationException::withMessages(['compliance' => 'The unverified payout allowance for this request has already been released. Request a new payout quote.']);
            }
            if ($existing->country_code !== $country || $existing->currency_code !== $currency || (int) $existing->amount_minor !== $amount) {
                throw new RuntimeException('Existing payout limit reservation does not match the immutable payout context.');
            }
            return $existing;
        }

        if ($amount > $single) {
            throw ValidationException::withMessages(['amount' => 'This payout exceeds the single-transaction limit for customers without verified KYC.']);
        }

        $now = now();
        $active = PayoutLimitReservation::query()
            ->where('user_id', $user->getKey())
            ->where('country_code', $country)
            ->where('currency_code', $currency)
            ->whereIn('status', [PayoutLimitReservation::STATUS_RESERVED, PayoutLimitReservation::STATUS_CONSUMED]);

        $dailyTotal = (int) (clone $active)->where('created_at', '>=', $now->copy()->startOfDay())->sum('amount_minor');
        if ($dailyTotal + $amount > $daily) {
            throw ValidationException::withMessages(['amount' => 'This payout would exceed your daily limit for customers without verified KYC.']);
        }

        $monthlyTotal = (int) (clone $active)->where('created_at', '>=', $now->copy()->startOfMonth())->sum('amount_minor');
        if ($monthlyTotal + $amount > $monthly) {
            throw ValidationException::withMessages(['amount' => 'This payout would exceed your monthly limit for customers without verified KYC.']);
        }

        return PayoutLimitReservation::query()->create([
            'payout_id' => $legacyId,
            'payout_transaction_id' => $canonical->getKey(),
            'user_id' => $user->getKey(),
            'country_code' => $country,
            'currency_code' => $currency,
            'amount_minor' => $amount,
            'status' => PayoutLimitReservation::STATUS_RESERVED,
            'reserved_at' => $now,
        ]);
    }

    public function consume(BtcMobileMoneyPayout|PayoutTransaction $payout): void
    {
        DB::transaction(function () use ($payout): void {
            $reservation = $this->findReservationForUpdate($payout);
            if (! $reservation || $reservation->status === PayoutLimitReservation::STATUS_CONSUMED) {
                return;
            }
            if ($reservation->status === PayoutLimitReservation::STATUS_RELEASED) {
                throw new RuntimeException('A released payout limit reservation cannot be consumed.');
            }
            $reservation->forceFill(['status' => PayoutLimitReservation::STATUS_CONSUMED, 'consumed_at' => now()])->save();
        }, 3);
    }

    public function release(BtcMobileMoneyPayout|PayoutTransaction $payout, string $reason): void
    {
        DB::transaction(function () use ($payout, $reason): void {
            $reservation = $this->findReservationForUpdate($payout);
            if (! $reservation || $reservation->status === PayoutLimitReservation::STATUS_RELEASED) {
                return;
            }
            $reservation->forceFill([
                'status' => PayoutLimitReservation::STATUS_RELEASED,
                'released_at' => now(),
                'release_reason' => mb_substr($reason, 0, 500),
            ])->save();
        }, 3);
    }
    private function findReservationForUpdate(BtcMobileMoneyPayout|PayoutTransaction $payout): ?PayoutLimitReservation
    {
        if ($payout instanceof PayoutTransaction) {
            return PayoutLimitReservation::query()
                ->where('payout_transaction_id', $payout->getKey())
                ->lockForUpdate()->first();
        }

        $canonicalId = PayoutTransaction::query()
            ->where('legacy_btc_mobile_money_payout_id', $payout->getKey())
            ->value('id');

        return PayoutLimitReservation::query()
            ->where(function ($query) use ($payout, $canonicalId): void {
                $query->where('payout_id', $payout->getKey());
                if ($canonicalId !== null) {
                    $query->orWhere('payout_transaction_id', $canonicalId);
                }
            })->lockForUpdate()->first();
    }

}
