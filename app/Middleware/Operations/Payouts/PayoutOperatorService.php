<?php

namespace App\Middleware\Operations\Payouts;

use App\Middleware\Compliance\Limits\PayoutLimitReservationService;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutTransaction;
use App\Models\PayoutLimitReservation;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Audited, fail-closed operator actions for exceptional payout reconciliation cases. */
final class PayoutOperatorService
{
    public function __construct(private readonly ActivityLogger $activityLogger)
    {
    }

    public function linkProviderReference(
        string $transferReference,
        string $providerReference,
        ?User $actor = null,
        ?Request $request = null,
        ?string $reason = null,
        ?string $providerEnvironment = null,
    ): bool {
        $transferReference = trim($transferReference);
        $providerReference = trim($providerReference);

        if ($transferReference === '' || $providerReference === '' || strlen($providerReference) > 100) {
            return false;
        }

        $updated = DB::transaction(function () use ($transferReference, $providerReference, $actor, $request, $reason, $providerEnvironment): bool {
            $canonical = PayoutTransaction::query()
                ->where('reference', $transferReference)
                ->lockForUpdate()
                ->first();
            if (! $canonical) {
                return false;
            }

            $legacy = $canonical->legacy_btc_mobile_money_payout_id !== null
                ? BtcMobileMoneyPayout::query()->whereKey($canonical->legacy_btc_mobile_money_payout_id)->lockForUpdate()->first()
                : null;
            if ($canonical->legacy_btc_mobile_money_payout_id !== null && ! $legacy) {
                return false;
            }

            $eligible = [PayoutTransaction::STATUS_PROVIDER_UNKNOWN, PayoutTransaction::STATUS_PROCESSING];
            if (! in_array($canonical->status, $eligible, true)
                || ($legacy && ! in_array($legacy->status, $eligible, true))
                || $canonical->provider === null
                || ($legacy && $legacy->provider !== null && ! hash_equals(strtolower((string) $canonical->provider), strtolower((string) $legacy->provider)))
                || $canonical->provider_reference !== null
                || ($legacy && $legacy->provider_reference !== null)
                || $canonical->reservation_released_at !== null
                || ($legacy && $legacy->reservation_released_at !== null)
                || $canonical->ledger_posted_at === null
                || ($legacy && $legacy->ledger_posted_at === null)
                || $canonical->provider_submission_claimed_at === null
                || ($legacy && $legacy->submission_started_at === null)
                || PayoutTransaction::query()->where('provider_reference', $providerReference)->where('id', '<>', $canonical->getKey())->exists()
                || ($legacy && BtcMobileMoneyPayout::query()->where('provider_reference', $providerReference)->where('id', '<>', $legacy->getKey())->exists())) {
                return false;
            }

            $requestedEnvironment = $providerEnvironment !== null ? strtolower(trim($providerEnvironment)) : null;
            $environment = trim((string) ($canonical->provider_environment ?: $requestedEnvironment));
            if (strtolower((string) $canonical->provider) === 'graph'
                && ! in_array($environment, ['sandbox', 'production'], true)) {
                return false;
            }
            if ($canonical->provider_environment !== null && $requestedEnvironment !== null
                && ! hash_equals((string) $canonical->provider_environment, $requestedEnvironment)) {
                return false;
            }

            $canonical->forceFill([
                'provider_reference' => $providerReference,
                'provider_checked_at' => null,
                'provider_environment' => strtolower((string) $canonical->provider) === 'graph' ? $environment : $canonical->provider_environment,
                'status' => PayoutTransaction::STATUS_PROCESSING,
            ])->save();

            if ($legacy) {
                $legacy->forceFill([
                    'provider' => $canonical->provider,
                    'provider_reference' => $providerReference,
                    'provider_checked_at' => null,
                    'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                ])->save();
            }

            $this->activityLogger->log(
                'bitcoin.payout.provider_reference_linked',
                $actor,
                'An operator linked a manually verified provider reference for payout reconciliation.',
                [
                    'transfer_reference' => $transferReference,
                    'provider_reference' => $providerReference,
                    'reason' => $reason,
                    'performed_via' => $actor ? 'admin_api' : 'artisan',
                ],
                $request,
            );

            return true;
        }, 3);

        return $updated;
    }

    public function releaseUnknownReservation(
        string $transferReference,
        ?User $actor = null,
        ?Request $request = null,
        ?string $reason = null,
    ): bool {
        $transferReference = trim($transferReference);
        if ($transferReference === '') {
            return false;
        }

        $reason = trim((string) ($reason ?: 'Operator verified with the assigned payout provider that no disbursement was accepted.'));
        $updated = DB::transaction(function () use ($transferReference, $reason, $actor, $request): bool {
            $canonical = PayoutTransaction::query()
                ->where('reference', $transferReference)
                ->lockForUpdate()
                ->first();
            if (! $canonical || ! $canonical->legacy_btc_mobile_money_payout_id) {
                return false;
            }

            $legacy = BtcMobileMoneyPayout::query()
                ->whereKey($canonical->legacy_btc_mobile_money_payout_id)
                ->lockForUpdate()
                ->first();
            if (! $legacy) {
                return false;
            }

            if ($canonical->status !== PayoutTransaction::STATUS_PROVIDER_UNKNOWN
                || $legacy->status !== BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN
                || $canonical->provider_reference !== null
                || $legacy->provider_reference !== null
                || $canonical->provider === null
                || ($legacy->provider !== null && ! hash_equals(strtolower((string) $canonical->provider), strtolower((string) $legacy->provider)))
                || $canonical->reserved_at === null
                || $legacy->reserved_at === null
                || $canonical->provider_submission_claimed_at === null
                || $legacy->submission_started_at === null
                || $canonical->reservation_released_at !== null
                || $legacy->reservation_released_at !== null
                || $canonical->ledger_posted_at !== null
                || $legacy->ledger_posted_at !== null
                || in_array(strtoupper((string) $canonical->provider_status), ['SUCCESSFUL', 'SETTLED', 'COMPLETED'], true)
                || in_array(strtoupper((string) $legacy->provider_status), ['SUCCESSFUL', 'SETTLED', 'COMPLETED'], true)
                || $canonical->provider_submission_claimed_at->gt(now()->subMinutes(15))
                || $legacy->submission_started_at->gt(now()->subMinutes(15))) {
                return false;
            }

            $limitReservation = PayoutLimitReservation::query()
                ->where('payout_transaction_id', $canonical->getKey())
                ->lockForUpdate()
                ->first();
            if ($limitReservation && $limitReservation->status !== PayoutLimitReservation::STATUS_RESERVED) {
                return false;
            }

            $now = now();
            $failure = 'Operator verified with the assigned payout provider that no disbursement was accepted. ' . $reason;
            $canonical->forceFill([
                'status' => PayoutTransaction::STATUS_FAILED,
                'reservation_released_at' => $now,
                'failure_reason' => $failure,
                'provider_status' => 'NOT_FOUND_VERIFIED',
                'provider_checked_at' => $now,
            ])->save();

            $legacy->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_FAILED,
                'reservation_released_at' => $now,
                'failure_reason' => $failure,
                'provider_status' => 'NOT_FOUND_VERIFIED',
                'provider_checked_at' => $now,
            ])->save();

            app(PayoutLimitReservationService::class)->release($canonical, $failure);
            app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                ->release('btc_fiat_payout', $canonical->reference, 'Provider absence was verified by an authorized operator.');

            $this->activityLogger->log(
                'bitcoin.payout.unknown_reservation_released',
                $actor,
                'An operator released an uncertain BTC reservation after verifying with the assigned provider that no payout exists.',
                [
                    'transfer_reference' => $transferReference,
                    'reason' => $reason,
                    'performed_via' => $actor ? 'admin_api' : 'artisan',
                ],
                $request,
            );

            return true;
        }, 3);

        return $updated;
    }
}
