<?php

namespace App\Middleware\Compliance\Limits;

use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutLimitReservation;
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
    public function reserve(User $user, BtcMobileMoneyPayout $payout, string $country, string $currency, int $amount, int $single, int $daily, int $monthly): PayoutLimitReservation
    {
        if ($amount < 1 || $single < 1 || $daily < 1 || $monthly < 1) {
            throw ValidationException::withMessages(['compliance' => 'Valid payout amount and all unverified payout limits are required.']);
        }

        $existing = PayoutLimitReservation::query()->where('payout_id', $payout->getKey())->lockForUpdate()->first();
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
            'payout_id' => $payout->getKey(),
            'user_id' => $user->getKey(),
            'country_code' => $country,
            'currency_code' => $currency,
            'amount_minor' => $amount,
            'status' => PayoutLimitReservation::STATUS_RESERVED,
            'reserved_at' => $now,
        ]);
    }

    public function consume(BtcMobileMoneyPayout $payout): void
    {
        DB::transaction(function () use ($payout): void {
            $reservation = PayoutLimitReservation::query()->where('payout_id', $payout->getKey())->lockForUpdate()->first();
            if (! $reservation || $reservation->status === PayoutLimitReservation::STATUS_CONSUMED) {
                return;
            }
            if ($reservation->status === PayoutLimitReservation::STATUS_RELEASED) {
                throw new RuntimeException('A released payout limit reservation cannot be consumed.');
            }
            $reservation->forceFill(['status' => PayoutLimitReservation::STATUS_CONSUMED, 'consumed_at' => now()])->save();
        }, 3);
    }

    public function release(BtcMobileMoneyPayout $payout, string $reason): void
    {
        DB::transaction(function () use ($payout, $reason): void {
            $reservation = PayoutLimitReservation::query()->where('payout_id', $payout->getKey())->lockForUpdate()->first();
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
}
