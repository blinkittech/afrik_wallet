<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayoutRiskAssessment;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PayoutRiskAssessmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([PayoutRiskAssessment::STATUS_PENDING, PayoutRiskAssessment::STATUS_CLEARED, PayoutRiskAssessment::STATUS_BLOCKED, PayoutRiskAssessment::STATUS_EXPIRED, PayoutRiskAssessment::STATUS_CANCELLED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PayoutRiskAssessment::query()->with(['user:uuid,name,email', 'payout:id,reference,status,payout_xaf,country_code', 'payoutTransaction:id,reference,status,recipient_amount_minor,currency_code,country_code', 'bitcoinPayout:id,reference,status,total_debit_sats,challenge_expires_at', 'lightningPayment:id,reference,status,amount_sats,fee_limit_sats,challenge_expires_at,expires_at'])->latest('id');
        if (! empty($data['status'])) $query->where('status', $data['status']);
        return response()->json(['success' => true, 'data' => $query->paginate($data['per_page'] ?? 25)]);
    }

    public function show(int $assessment): JsonResponse
    {
        $record = PayoutRiskAssessment::query()->with(['user:uuid,name,email', 'payout', 'payoutTransaction', 'bitcoinPayout', 'lightningPayment', 'reviewer:uuid,name,email'])->findOrFail($assessment);
        $payout = $record->payout;
        $canonical = $record->payoutTransaction;

        return response()->json(['success' => true, 'data' => [
            'id' => $record->id,
            'payout_id' => $record->payout_id,
            'payout_transaction_id' => $record->payout_transaction_id,
            'bitcoin_payout_id' => $record->bitcoin_payout_id,
            'lightning_payment_id' => $record->lightning_payment_id,
            'user' => $record->user ? [
                'uuid' => $record->user->uuid,
                'name' => $record->user->name,
                'email' => $record->user->email,
            ] : null,
            'country_code' => $record->country_code,
            'currency_code' => $record->currency_code,
            'amount_minor' => (int) $record->amount_minor,
            'risk_score' => (int) $record->risk_score,
            'decision' => $record->decision,
            'status' => $record->status,
            'reasons' => $record->reasons,
            'reviewed_by' => $record->reviewed_by,
            'reviewed_at' => $record->reviewed_at?->toISOString(),
            'review_reason' => $record->review_reason,
            'reviewer' => $record->reviewer ? [
                'uuid' => $record->reviewer->uuid,
                'name' => $record->reviewer->name,
                'email' => $record->reviewer->email,
            ] : null,
            'payout_transaction' => $canonical ? [
                'id' => $canonical->id, 'reference' => $canonical->reference,
                'status' => $canonical->status, 'country_code' => $canonical->country_code,
                'currency_code' => $canonical->currency_code, 'payout_rail' => $canonical->payout_rail,
                'operator' => $canonical->operator,
                'recipient_amount_minor' => (int) $canonical->recipient_amount_minor,
                'provider' => $canonical->provider, 'provider_reference' => $canonical->provider_reference,
                'provider_status' => $canonical->provider_status,
            ] : null,
            'payout' => $payout ? [
                'id' => $payout->id,
                'reference' => $payout->reference,
                'status' => $payout->status,
                'country_code' => $payout->country_code,
                'operator' => $payout->operator,
                'recipient_phone' => $payout->recipient_phone,
                'payout_amount_minor' => (int) $payout->payout_xaf,
                'provider' => $payout->provider,
                'provider_reference' => $payout->provider_reference,
                'provider_status' => $payout->provider_status,
            ] : null,
            'bitcoin_payout' => $record->bitcoinPayout ? [
                'id' => $record->bitcoinPayout->id,
                'reference' => $record->bitcoinPayout->reference,
                'status' => $record->bitcoinPayout->status,
                'amount_sats' => (int) $record->bitcoinPayout->total_debit_sats,
            ] : null,
            'lightning_payment' => $record->lightningPayment ? [
                'id' => $record->lightningPayment->id,
                'reference' => $record->lightningPayment->reference,
                'status' => $record->lightningPayment->status,
                'amount_sats' => (int) $record->lightningPayment->amount_sats,
                'fee_limit_sats' => (int) $record->lightningPayment->fee_limit_sats,
            ] : null,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ]]);
    }

    public function decide(Request $request, int $assessment, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['clear', 'block'])],
            'reason' => ['required', 'string', 'min:10', 'max:3000'],
        ]);

        $record = DB::transaction(function () use ($request, $assessment, $activity, $data): PayoutRiskAssessment {
            // Match customer cancellation/expiry lock order. Lock the subject user
            // before the assessment and payout/payment rows to avoid deadlocks.
            $preview = PayoutRiskAssessment::query()->findOrFail($assessment);
            \App\Models\User::query()->whereKey($preview->user_id)->lockForUpdate()->firstOrFail();
            $record = PayoutRiskAssessment::query()->whereKey($assessment)->lockForUpdate()->firstOrFail();
            abort_if(
                (string) $record->user_id === (string) $request->user()->getKey(),
                403,
                'Administrators cannot decide risk assessments for their own transactions.'
            );
            abort_unless($record->status === PayoutRiskAssessment::STATUS_PENDING, 409, 'This risk assessment has already been reviewed.');
            $status = $data['decision'] === 'clear' ? PayoutRiskAssessment::STATUS_CLEARED : PayoutRiskAssessment::STATUS_BLOCKED;
            $record->forceFill([
                'status' => $status,
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $data['reason'],
            ])->save();
            if ($data['decision'] === 'clear' && $record->payoutTransaction) {
                $canonical = $record->payoutTransaction()->lockForUpdate()->first();
                if ($canonical && $canonical->status === \App\Models\PayoutTransaction::STATUS_COMPLIANCE_REVIEW) {
                    $nextStatus = $canonical->quote_expires_at?->isFuture() && $canonical->challenge_expires_at?->isFuture()
                        ? \App\Models\PayoutTransaction::STATUS_PENDING_2FA
                        : \App\Models\PayoutTransaction::STATUS_EXPIRED;
                    $canonical->forceFill(['status' => $nextStatus])->save();
                    if ($nextStatus === \App\Models\PayoutTransaction::STATUS_EXPIRED) {
                        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                            ->release('btc_fiat_payout', $canonical->reference, 'Payout quote expired during compliance review.');
                    }
                }
            }
            if ($data['decision'] === 'clear' && $record->payout) {
                $payout = $record->payout()->lockForUpdate()->first();
                if ($payout && $payout->status === \App\Models\BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW) {
                    $nextStatus = $payout->quote_expires_at?->isFuture() && $payout->challenge_expires_at?->isFuture()
                        ? \App\Models\BtcMobileMoneyPayout::STATUS_PENDING_2FA
                        : \App\Models\BtcMobileMoneyPayout::STATUS_EXPIRED;
                    $payout->forceFill(['status' => $nextStatus])->save();
                    if ($nextStatus === \App\Models\BtcMobileMoneyPayout::STATUS_EXPIRED) {
                        app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class)
                            ->release('btc_fiat_payout', $payout->reference, 'Payout quote expired during compliance review.');
                    }
                }
            }
            $limits = app(\App\Middleware\Compliance\Limits\SharedTransactionLimitService::class);
            $releaseReason = 'Compliance review blocked this outgoing transaction.';

            if ($record->bitcoinPayout) {
                $subject = $record->bitcoinPayout()->lockForUpdate()->first();
                if ($subject && $subject->status === \App\Models\BitcoinPayout::STATUS_COMPLIANCE_REVIEW) {
                    if ($data['decision'] === 'block') {
                        $subject->forceFill(['status' => \App\Models\BitcoinPayout::STATUS_FAILED, 'failure_reason' => $releaseReason])->save();
                        $limits->release('btc_layer1_send', $subject->reference, $releaseReason);
                    } else {
                        $valid = $subject->challenge_expires_at?->isFuture() ?? false;
                        $subject->forceFill(['status' => $valid ? \App\Models\BitcoinPayout::STATUS_PENDING_2FA : \App\Models\BitcoinPayout::STATUS_EXPIRED])->save();
                        if (! $valid) $limits->release('btc_layer1_send', $subject->reference, 'Authorization expired during compliance review.');
                    }
                }
            }

            if ($record->lightningPayment) {
                $subject = $record->lightningPayment()->lockForUpdate()->first();
                if ($subject && $subject->status === \App\Models\LightningPayment::STATUS_COMPLIANCE_REVIEW) {
                    if ($data['decision'] === 'block') {
                        $subject->forceFill(['status' => \App\Models\LightningPayment::STATUS_FAILED, 'failure_reason' => $releaseReason])->save();
                        $limits->release('lightning_send', $subject->reference, $releaseReason);
                    } else {
                        $valid = ($subject->challenge_expires_at?->isFuture() ?? false) && ($subject->expires_at?->isFuture() ?? false);
                        $subject->forceFill(['status' => $valid ? \App\Models\LightningPayment::STATUS_PENDING_2FA : \App\Models\LightningPayment::STATUS_EXPIRED])->save();
                        if (! $valid) $limits->release('lightning_send', $subject->reference, 'Authorization or invoice expired during compliance review.');
                    }
                }
            }

            if ($data['decision'] === 'block') {
                if ($record->payoutTransaction) {
                    $subject = $record->payoutTransaction()->lockForUpdate()->first();
                    if ($subject && $subject->status === \App\Models\PayoutTransaction::STATUS_COMPLIANCE_REVIEW) {
                        $subject->forceFill(['status' => \App\Models\PayoutTransaction::STATUS_FAILED, 'failure_reason' => $releaseReason])->save();
                        $limits->release('btc_fiat_payout', $subject->reference, $releaseReason);
                    }
                }
                if ($record->payout) {
                    $subject = $record->payout()->lockForUpdate()->first();
                    if ($subject && $subject->status === \App\Models\BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW) {
                        $subject->forceFill(['status' => \App\Models\BtcMobileMoneyPayout::STATUS_FAILED, 'failure_reason' => $releaseReason])->save();
                        $limits->release('btc_fiat_payout', $subject->reference, $releaseReason);
                    }
                }
            }

            $activity->log('payout_risk.reviewed', $request->user(), 'Outgoing transaction risk assessment reviewed.', [
                'assessment_id' => $record->getKey(), 'payout_id' => $record->payout_id,
                'payout_transaction_id' => $record->payout_transaction_id,
                'bitcoin_payout_id' => $record->bitcoin_payout_id,
                'lightning_payment_id' => $record->lightning_payment_id,
                'decision' => $data['decision'], 'reason' => $data['reason'],
            ], $request);
            return $record->fresh(['user', 'payout', 'payoutTransaction', 'bitcoinPayout', 'lightningPayment', 'reviewer']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'Outgoing transaction risk assessment updated.', 'data' => $record]);
    }
}
