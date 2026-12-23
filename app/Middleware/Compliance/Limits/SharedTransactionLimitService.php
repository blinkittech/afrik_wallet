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
    /**
     * Read-only customer-facing view of the same policy and reservation data
     * used by reserve(). This method never creates or mutates a reservation.
     */
    public function snapshot(
        User $user,
        string $type,
        string $denomination,
        ?string $country = null,
        ?string $providerIdentifier = null
    ): array {
        if (! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $type)
            || ! preg_match('/^[A-Z][A-Z0-9_]{1,7}$/', $denomination)) {
            throw ValidationException::withMessages(['limit' => 'Invalid transaction limit context.']);
        }

        $user->loadMissing(['kycProfile', 'profile']);
        $kyc = $user->kycProfile;
        $verified = $kyc?->isVerified() ?? false;
        $kycStatus = $verified ? 'verified' : 'unverified';
        $country = strtoupper(trim($country ?: ($kyc?->residence_country ?: ($user->profile?->country_code ?: config('customer_kyc.country', '')))));
        $providerIdentifier = $type === 'btc_fiat_payout' ? strtolower(trim((string) $providerIdentifier)) : null;
        if ($providerIdentifier !== null && $providerIdentifier !== '' && ! preg_match('/^[a-z0-9_-]{1,64}$/', $providerIdentifier)) {
            throw ValidationException::withMessages(['limit' => 'Invalid payout adapter context.']);
        }
        if ($providerIdentifier === '') $providerIdentifier = null;
        $now = now();

        $policyQuery = TransactionLimitPolicy::query()
            ->where('transaction_type', $type)
            ->where('kyc_status', $kycStatus)
            ->where('denomination', $denomination)
            ->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $now))
            ->where(fn ($q) => $country === ''
                ? $q->whereNull('country_code')
                : $q->where(fn ($countryQuery) => $countryQuery->where('country_code', $country)->orWhereNull('country_code')));
        if ($providerIdentifier !== null) {
            $policyQuery->where(fn ($q) => $q->where('provider_identifier', $providerIdentifier)->orWhereNull('provider_identifier'))
                ->orderByRaw('CASE WHEN provider_identifier IS NULL THEN 1 ELSE 0 END');
        } else {
            $policyQuery->whereNull('provider_identifier');
        }
        $policy = $policyQuery->orderByRaw('CASE WHEN country_code IS NULL THEN 1 ELSE 0 END')->first();

        $usage = TransactionLimitReservation::query()
            ->where('user_id', $user->getKey())
            ->where('transaction_type', $type)
            ->where('denomination', $denomination)
            ->whereIn('status', [TransactionLimitReservation::RESERVED, TransactionLimitReservation::CONSUMED]);
        if ($policy?->provider_identifier !== null) {
            $usage->where(fn ($q) => $q->where('provider_identifier', $policy->provider_identifier)->orWhereNull('provider_identifier'));
        } elseif ($type !== 'btc_fiat_payout') {
            $usage->whereNull('provider_identifier');
        }
        $dailyUsed = (int) (clone $usage)->where('created_at', '>=', $now->copy()->startOfDay())->sum('amount');
        $monthlyUsed = (int) (clone $usage)->where('created_at', '>=', $now->copy()->startOfMonth())->sum('amount');
        $dailyReserved = (int) (clone $usage)->where('status', TransactionLimitReservation::RESERVED)->where('created_at', '>=', $now->copy()->startOfDay())->sum('amount');
        $monthlyReserved = (int) (clone $usage)->where('status', TransactionLimitReservation::RESERVED)->where('created_at', '>=', $now->copy()->startOfMonth())->sum('amount');

        $blockedReason = $this->complianceBlockReason($user, $kyc, $country, $type);
        if ($blockedReason === null && ! $policy) {
            $blockedReason = 'policy_not_configured';
        } elseif ($blockedReason === null && ($policy->single_limit < 1 || $policy->daily_limit < $policy->single_limit || $policy->monthly_limit < $policy->daily_limit)) {
            $blockedReason = 'policy_configuration_invalid';
        } elseif ($blockedReason === null && $dailyUsed >= (int) $policy->daily_limit) {
            $blockedReason = 'daily_limit_reached';
        } elseif ($blockedReason === null && $monthlyUsed >= (int) $policy->monthly_limit) {
            $blockedReason = 'monthly_limit_reached';
        }

        $dailyRemaining = $policy ? max(0, (int) $policy->daily_limit - $dailyUsed) : null;
        $monthlyRemaining = $policy ? max(0, (int) $policy->monthly_limit - $monthlyUsed) : null;

        return [
            'transaction_type' => $type,
            'provider_identifier' => $policy?->provider_identifier,
            'country_code' => $country !== '' ? $country : null,
            'kyc_status' => $kycStatus,
            'denomination' => $denomination,
            'eligible' => $blockedReason === null,
            'blocked_reason' => $blockedReason,
            'limits' => $policy ? [
                'single' => (int) $policy->single_limit,
                'daily' => (int) $policy->daily_limit,
                'monthly' => (int) $policy->monthly_limit,
                'policy_id' => $policy->getKey(),
            ] : null,
            'usage' => [
                'daily' => $dailyUsed,
                'monthly' => $monthlyUsed,
                'daily_reserved' => $dailyReserved,
                'monthly_reserved' => $monthlyReserved,
            ],
            'remaining' => $policy ? [
                'single' => max(0, min((int) $policy->single_limit, (int) $dailyRemaining, (int) $monthlyRemaining)),
                'daily' => $dailyRemaining,
                'monthly' => $monthlyRemaining,
            ] : null,
            'resets_at' => [
                'daily' => $now->copy()->addDay()->startOfDay()->toIso8601String(),
                'monthly' => $now->copy()->addMonthNoOverflow()->startOfMonth()->toIso8601String(),
            ],
        ];
    }

    public function reserve(
        User $user,
        string $type,
        string $reference,
        int $amount,
        string $denomination,
        ?string $country = null,
        ?string $providerIdentifier = null
    ): TransactionLimitReservation {
        if ($amount < 1
            || ! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $type)
            || ! preg_match('/^[A-Z][A-Z0-9_]{1,7}$/', $denomination)
            || trim($reference) === ''
            || strlen($reference) > 100) {
            throw ValidationException::withMessages(['limit' => 'Invalid transaction limit context.']);
        }

        $providerIdentifier = $type === 'btc_fiat_payout' ? strtolower(trim((string) $providerIdentifier)) : null;
        if ($providerIdentifier !== null && $providerIdentifier !== '' && ! preg_match('/^[a-z0-9_-]{1,64}$/', $providerIdentifier)) {
            throw ValidationException::withMessages(['limit' => 'Invalid payout adapter context.']);
        }
        if ($providerIdentifier === '') $providerIdentifier = null;

        return DB::transaction(function () use ($user, $type, $reference, $amount, $denomination, $country, $providerIdentifier) {
            // Serializes all reservations for one customer, including concurrent
            // requests across the three outgoing transaction types.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! $lockedUser->isAccountActive()) {
                throw ValidationException::withMessages(['compliance' => 'This customer account is suspended or blocked from outgoing transactions.']);
            }

            $kyc = $lockedUser->kycProfile;
            $country = strtoupper(trim($country ?: ($kyc?->residence_country ?: ($lockedUser->profile?->country_code ?: config('customer_kyc.country', '')))));
            $verified = $kyc?->isVerified() ?? false;
            $blockReason = $this->complianceBlockReason($lockedUser, $kyc, $country, $type);
            if ($blockReason !== null) {
                $messages = [
                    'account_suspended' => 'This customer account is suspended or blocked from outgoing transactions.',
                    'kyc_suspended_or_revoked' => 'Customer KYC is suspended or revoked. Outgoing transactions are blocked.',
                    'country_restricted' => 'Outgoing transactions are not permitted from this country.',
                    'kyc_verification_required' => 'Customer identity verification is required for this transaction in this country.',
                ];
                throw ValidationException::withMessages(['compliance' => $messages[$blockReason] ?? 'This transaction is not permitted by the compliance policy.']);
            }
            $kycStatus = $verified ? 'verified' : 'unverified';
            $country = strtoupper(trim($country ?: ($kyc?->residence_country ?: ($lockedUser->profile?->country_code ?: config('customer_kyc.country', '')))));
            $now = now();

            $policyQuery = TransactionLimitPolicy::query()
                ->where('transaction_type', $type)
                ->where('kyc_status', $kycStatus)
                ->where('denomination', $denomination)
                ->where('is_enabled', true)
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $now))
                ->where(fn ($q) => $q->where('country_code', $country)->orWhereNull('country_code'));
            if ($providerIdentifier !== null) {
                $policyQuery->where(fn ($q) => $q->where('provider_identifier', $providerIdentifier)->orWhereNull('provider_identifier'))
                    ->orderByRaw('CASE WHEN provider_identifier IS NULL THEN 1 ELSE 0 END');
            } else {
                $policyQuery->whereNull('provider_identifier');
            }
            $policy = $policyQuery->orderByRaw('CASE WHEN country_code IS NULL THEN 1 ELSE 0 END')->first();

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
                    || $existing->denomination !== $denomination
                    || strtolower((string) ($existing->provider_identifier ?? '')) !== strtolower((string) ($providerIdentifier ?? ''))) {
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
            if ($policy->provider_identifier !== null) {
                $usage->where(fn ($q) => $q->where('provider_identifier', $policy->provider_identifier)->orWhereNull('provider_identifier'));
            } elseif ($type !== 'btc_fiat_payout') {
                $usage->whereNull('provider_identifier');
            }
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
                'provider_identifier' => $providerIdentifier,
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
                    'provider_identifier' => $providerIdentifier,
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

    private function complianceBlockReason(User $user, ?CustomerKycProfile $kyc, string $country, string $type): ?string
    {
        if (! $user->isAccountActive()) {
            return 'account_suspended';
        }

        if ($kyc && in_array($kyc->status, [CustomerKycProfile::STATUS_SUSPENDED, CustomerKycProfile::STATUS_REVOKED], true)) {
            return 'kyc_suspended_or_revoked';
        }

        $country = strtoupper(trim($country));
        $restrictedCountries = array_map('strtoupper', (array) config('customer_kyc.transaction_policy.restricted_countries', []));
        $restrictedByType = (array) config('customer_kyc.transaction_policy.restricted_countries_by_type', []);
        $typeRestrictedCountries = array_map('strtoupper', (array) ($restrictedByType[$type] ?? []));
        if ($country !== '' && (in_array($country, $restrictedCountries, true) || in_array($country, $typeRestrictedCountries, true))) {
            return 'country_restricted';
        }

        $mandatoryCountries = array_map('strtoupper', (array) config('customer_kyc.transaction_policy.mandatory_countries', []));
        if ($type === 'btc_fiat_payout') {
            $mandatoryCountries = array_merge($mandatoryCountries, array_map('strtoupper', (array) config('customer_kyc.payout_policy.mandatory_countries', [])));
        }
        if ($country !== '' && in_array($country, $mandatoryCountries, true) && ! ($kyc?->isVerified() ?? false)) {
            return 'kyc_verification_required';
        }

        return null;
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
