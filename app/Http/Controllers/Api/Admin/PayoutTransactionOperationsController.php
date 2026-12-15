<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Operations\Payouts\PayoutOperatorService;
use App\Middleware\Payments\Payouts\PayoutExecutionOrchestrator;
use App\Models\PayoutTransaction;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PayoutTransactionOperationsController extends Controller
{
    public function linkProviderReference(Request $request, int $payout, PayoutOperatorService $operators): JsonResponse
    {
        $data = $request->validate([
            'provider_reference' => ['required', 'string', 'min:2', 'max:100'],
            'provider_verified' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $transaction = PayoutTransaction::query()->findOrFail($payout);

        if (! $operators->linkProviderReference(
            $transaction->reference,
            $data['provider_reference'],
            $request->user(),
            $request,
            $data['reason'],
        )) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'payout_not_eligible', 'message' => 'The payout is not eligible for provider-reference linking. No payout was submitted.'],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Provider reference linked. Reconciliation is still required. No payout was submitted.',
            'data' => PayoutTransaction::query()->whereKey($transaction->id)->firstOrFail()->only([
                'id', 'reference', 'provider', 'provider_reference', 'provider_status', 'status', 'provider_checked_at',
            ]),
        ]);
    }

    public function releaseUnknownReservation(Request $request, int $payout, PayoutOperatorService $operators): JsonResponse
    {
        $data = $request->validate([
            'provider_absence_verified' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:20', 'max:2000'],
        ]);
        $transaction = PayoutTransaction::query()->findOrFail($payout);

        if (! $operators->releaseUnknownReservation(
            $transaction->reference,
            $request->user(),
            $request,
            $data['reason'],
        )) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'payout_not_eligible', 'message' => 'The uncertain payout is not eligible for reservation release. No changes were made.'],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'The verified unknown payout reservation was released. No provider submission was made.',
            'data' => PayoutTransaction::query()->whereKey($transaction->id)->firstOrFail()->only([
                'id', 'reference', 'provider', 'provider_status', 'status', 'reservation_released_at', 'failure_reason',
            ]),
        ]);
    }

    public function reconcile(
        Request $request,
        int $payout,
        PayoutExecutionOrchestrator $execution,
        ActivityLogger $activity,
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $transaction = PayoutTransaction::query()->with('legacyMobileMoneyPayout')->findOrFail($payout);
        $legacy = $transaction->legacyMobileMoneyPayout;

        if (! $transaction->provider_reference
            || ! in_array($transaction->status, [
                PayoutTransaction::STATUS_PROCESSING,
                PayoutTransaction::STATUS_PROVIDER_UNKNOWN,
                PayoutTransaction::STATUS_AMOUNT_MISMATCH,
            ], true)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'payout_not_reconcilable', 'message' => 'The payout has no linked provider reference or is not in a reconcilable state.'],
            ], 409);
        }

        $activity->log(
            'bitcoin.payout.reconciliation_requested',
            $request->user(),
            'An administrator requested a provider status reconciliation. This operation never submits a payout.',
            ['payout_transaction_id' => $transaction->id, 'reference' => $transaction->reference, 'provider' => $transaction->provider, 'reason' => $data['reason']],
            $request,
        );

        try {
            if ($legacy) {
                $execution->reconcile($legacy);
            } else {
                // Canonical-only payouts have no legacy Mobile Money projection.
                // Reconcile directly against the provider adapter frozen on the
                // canonical transaction, without creating or requiring a legacy row.
                $execution->reconcileCanonical($transaction);
            }
        } catch (Throwable $exception) {
            report($exception);
            $activity->log(
                'bitcoin.payout.reconciliation_failed',
                $request->user(),
                'An administrator-triggered provider status lookup failed. Existing reservations were not manually released.',
                ['payout_transaction_id' => $transaction->id, 'reference' => $transaction->reference, 'reason' => $data['reason']],
                $request,
            );

            return response()->json([
                'success' => false,
                'error' => ['code' => 'payout_reconciliation_failed', 'message' => 'Provider reconciliation failed. The payout reservation remains subject to the existing reconciliation rules.'],
            ], 502);
        }

        $fresh = PayoutTransaction::query()->findOrFail($transaction->id);
        return response()->json([
            'success' => true,
            'message' => 'Provider status reconciliation completed. No payout was submitted.',
            'data' => $fresh->only([
                'id', 'reference', 'provider', 'provider_reference', 'provider_status', 'status',
                'provider_checked_at', 'settled_at', 'ledger_posted_at', 'refunded_at',
                'reservation_released_at', 'failure_reason',
            ]),
        ]);
    }
}
