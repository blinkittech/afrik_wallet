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
            'status' => ['nullable', Rule::in([PayoutRiskAssessment::STATUS_PENDING, PayoutRiskAssessment::STATUS_CLEARED, PayoutRiskAssessment::STATUS_BLOCKED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PayoutRiskAssessment::query()->with(['user:uuid,name,email', 'payout:id,reference,status,payout_xaf,country_code'])->latest('id');
        if (! empty($data['status'])) $query->where('status', $data['status']);
        return response()->json(['success' => true, 'data' => $query->paginate($data['per_page'] ?? 25)]);
    }

    public function show(int $assessment): JsonResponse
    {
        $record = PayoutRiskAssessment::query()->with(['user:uuid,name,email', 'payout', 'reviewer:uuid,name,email'])->findOrFail($assessment);
        return response()->json(['success' => true, 'data' => $record]);
    }

    public function decide(Request $request, int $assessment, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['clear', 'block'])],
            'reason' => ['required', 'string', 'min:10', 'max:3000'],
        ]);

        $record = DB::transaction(function () use ($request, $assessment, $activity, $data): PayoutRiskAssessment {
            $record = PayoutRiskAssessment::query()->whereKey($assessment)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === PayoutRiskAssessment::STATUS_PENDING, 409, 'This risk assessment has already been reviewed.');
            $status = $data['decision'] === 'clear' ? PayoutRiskAssessment::STATUS_CLEARED : PayoutRiskAssessment::STATUS_BLOCKED;
            $record->forceFill([
                'status' => $status,
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $data['reason'],
            ])->save();
            if ($data['decision'] === 'clear' && $record->payout) {
                $payout = $record->payout()->lockForUpdate()->first();
                if ($payout && $payout->status === \App\Models\BtcMobileMoneyPayout::STATUS_COMPLIANCE_REVIEW) {
                    $nextStatus = $payout->quote_expires_at?->isFuture() && $payout->challenge_expires_at?->isFuture()
                        ? \App\Models\BtcMobileMoneyPayout::STATUS_PENDING_2FA
                        : \App\Models\BtcMobileMoneyPayout::STATUS_EXPIRED;
                    $payout->forceFill(['status' => $nextStatus])->save();
                }
            }
            $activity->log('payout_risk.reviewed', $request->user(), 'Payout risk assessment reviewed.', [
                'assessment_id' => $record->getKey(), 'payout_id' => $record->payout_id,
                'decision' => $data['decision'], 'reason' => $data['reason'],
            ], $request);
            return $record->fresh(['user', 'payout', 'reviewer']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'Payout risk assessment updated.', 'data' => $record]);
    }
}
