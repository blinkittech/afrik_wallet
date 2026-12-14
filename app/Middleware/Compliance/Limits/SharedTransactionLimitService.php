<?php

namespace App\Middleware\Compliance\Limits;

use App\Models\CustomerKycProfile;
use App\Models\TransactionLimitPolicy;
use App\Models\TransactionLimitReservation;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Shared outgoing limit engine for BTC Layer 1, Lightning and BTC-to-fiat.
 * Amounts are integer base units: SAT for Bitcoin rails and minor currency
 * units for fiat rails. Callers reserve before an external side effect.
 */
class SharedTransactionLimitService
{
    public function reserve(
        User $user,
        string $type,
        string $reference,
        int $amount,
        string $denomination,
        ?string $country = null
    ): TransactionLimitReservation {
        if ($amount < 1
            || ! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $type)
            || ! preg_match('/^[A-Z][A-Z0-9_]{1,7}$/', $denomination)
            || trim($reference) === ''
            || strlen($reference) > 100) {
            throw ValidationException::withMessages(['limit' => 'Invalid transaction limit context.']);
        }

        return DB::transaction(function () use ($user, $type, $reference, $amount, $denomination, $country) {
            // Serializes all reservations for one customer, including concurrent
            // requests across the three outgoing transaction types.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (isset($lockedUser->status) && ! in_array($lockedUser->status, ['active', 'verified'], true)) {
                throw ValidationException::withMessages(['compliance' => 'This customer account is not permitted to make outgoing transactions.']);
            }

            $kyc = $lockedUser->kycProfile;
            if ($kyc && in_array($kyc->status, [CustomerKycProfile::STATUS_SUSPENDED, CustomerKycProfile::STATUS_REVOKED], true)) {
                throw ValidationException::withMessages(['compliance' => 'Customer KYC is suspended or revoked. Outgoing transactions are blocked.']);
            }

            $verified = $kyc?->isVerified() ?? false;
            $kycStatus = $verified ? 'verified' : 'unverified';
            $country = strtoupper($country ?: ($kyc?->residence_country ?: ($lockedUser->profile?->country_code ?: '')));
            $now = now();

            $policy = TransactionLimitPolicy::query()
                ->where('transaction_type', $type)
                ->where('kyc_status', $kycStatus)
                ->where('denomination', $denomination)
                ->where('is_enabled', true)
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $now))
                ->where(fn ($q) => $q->where('country_code', $country)->orWhereNull('country_code'))
                ->orderByRaw('CASE WHEN country_code IS NULL THEN 1 ELSE 0 END')
                ->first();

            if (! $policy) {
                throw ValidationException::withMessages(['compliance' => 'No active transaction limit policy is configured for this country, KYC status, transaction type and denomination.']);
            }
            if ($policy->single_limit < 1 || $policy->daily_limit < $policy->single_limit || $policy->monthly_limit < $policy->daily_limit) {
                throw new RuntimeException('The configured transaction limit policy is internally inconsistent.');
            }
            if ($amount > $policy->single_limit) {
                throw ValidationException::withMessages(['amount' => 'This transaction exceeds the per-transaction limit.']);
            }

            $existing = TransactionLimitReservation::query()
                ->where('transaction_type', $type)
                ->where('transaction_reference', $reference)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ((string) $existing->user_id !== (string) $lockedUser->getKey()
                    || (int) $existing->amount !== $amount
                    || $existing->denomination !== $denomination) {
                    throw new RuntimeException('Transaction limit reservation reference was reused with different immutable context.');
                }
                if ($existing->status === TransactionLimitReservation::RELEASED) {
                    throw ValidationException::withMessages(['limit' => 'The allowance for this transaction was released. Create a new transaction.']);
                }
            }

            $usage = TransactionLimitReservation::query()
                ->where('user_id', $lockedUser->getKey())
                ->where('transaction_type', $type)
                ->where('denomination', $denomination)
                ->whereIn('status', [TransactionLimitReservation::RESERVED, TransactionLimitReservation::CONSUMED]);
            if ($existing) {
                $usage->whereKeyNot($existing->getKey());
            }

            $daily = (int) (clone $usage)->where('created_at', '>=', $now->copy()->startOfDay())->sum('amount');
            if ($daily + $amount > $policy->daily_limit) {
                throw ValidationException::withMessages(['amount' => 'This transaction would exceed the daily limit.']);
            }
            $monthly = (int) (clone $usage)->where('created_at', '>=', $now->copy()->startOfMonth())->sum('amount');
            if ($monthly + $amount > $policy->monthly_limit) {
                throw ValidationException::withMessages(['amount' => 'This transaction would exceed the monthly limit.']);
            }

            if ($existing) {
                return $existing;
            }

            $reservation = TransactionLimitReservation::query()->create([
                'user_id' => $lockedUser->getKey(),
                'transaction_type' => $type,
                'transaction_reference' => $reference,
                'country_code' => $country ?: null,
                'kyc_status' => $kycStatus,
                'denomination' => $denomination,
                'amount' => $amount,
                'status' => TransactionLimitReservation::RESERVED,
                'reserved_at' => $now,
            ]);

            app(ActivityLogger::class)->log('compliance.transaction_limit_reserved', $lockedUser,
                'Outgoing transaction allowance was reserved.', [
                    'transaction_type' => $type,
                    'transaction_reference' => $reference,
                    'amount' => $amount,
                    'denomination' => $denomination,
                    'country_code' => $country ?: null,
                    'kyc_status' => $kycStatus,
                ]);

            return $reservation;
        }, 3);
    }

    public function consume(string $type, string $reference): void
    {
        DB::transaction(function () use ($type, $reference): void {
            $reservation = $this->findForUpdate($type, $reference);
            if (! $reservation || $reservation->status === TransactionLimitReservation::CONSUMED) return;
            if ($reservation->status === TransactionLimitReservation::RELEASED) {
                throw new RuntimeException('A released transaction limit reservation cannot be consumed.');
            }
            $reservation->forceFill(['status' => TransactionLimitReservation::CONSUMED, 'consumed_at' => now()])->save();
            app(ActivityLogger::class)->log('compliance.transaction_limit_consumed', $reservation->user,
                'Reserved transaction allowance was consumed.', ['transaction_type' => $type, 'transaction_reference' => $reference, 'amount' => $reservation->amount, 'denomination' => $reservation->denomination]);
        }, 3);
    }

    public function release(string $type, string $reference, string $reason): void
    {
        DB::transaction(function () use ($type, $reference, $reason): void {
            $reservation = $this->findForUpdate($type, $reference);
            if (! $reservation || $reservation->status === TransactionLimitReservation::RELEASED) return;
            if ($reservation->status === TransactionLimitReservation::CONSUMED) {
                throw new RuntimeException('A consumed transaction limit reservation cannot be released.');
            }
            $reservation->forceFill([
                'status' => TransactionLimitReservation::RELEASED,
                'released_at' => now(),
                'release_reason' => mb_substr($reason, 0, 500),
            ])->save();
            app(ActivityLogger::class)->log('compliance.transaction_limit_released', $reservation->user,
                'Reserved transaction allowance was released after a confirmed non-settlement.', [
                    'transaction_type' => $type,
                    'transaction_reference' => $reference,
                    'amount' => $reservation->amount,
                    'denomination' => $reservation->denomination,
                    'reason' => mb_substr($reason, 0, 500),
                ]);
        }, 3);
    }

    private function findForUpdate(string $type, string $reference): ?TransactionLimitReservation
    {
        return TransactionLimitReservation::query()
            ->where('transaction_type', $type)
            ->where('transaction_reference', $reference)
            ->lockForUpdate()
            ->first();
    }
}
