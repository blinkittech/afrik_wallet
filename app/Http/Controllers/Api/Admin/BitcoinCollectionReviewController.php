<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Collections\BitcoinCollectionLifecycleService;
use App\Models\BitcoinCollectionSession;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class BitcoinCollectionReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $sessions = BitcoinCollectionSession::query()
            ->with(['owner', 'walletAddress', 'reviewer'])
            ->withSum(['deposits as credited_amount_sats' => fn ($query) => $query
                ->where('status', 'credited')->whereNotNull('credited_at')], 'amount_sats')
            ->withSum(['deposits as pending_amount_sats' => fn ($query) => $query
                ->whereIn('status', ['detected', 'confirming', 'confirmed'])->whereNull('credited_at')], 'amount_sats')
            ->where('status', BitcoinCollectionSession::STATUS_REVIEW_REQUIRED)
            ->orderBy('first_payment_detected_at')
            ->paginate((int) ($data['per_page'] ?? 25));

        return response()->json([
            'success' => true,
            'data' => $sessions->through(fn (BitcoinCollectionSession $session) => $this->present($session)),
        ]);
    }

    public function approve(Request $request, string $uuid, BitcoinCollectionLifecycleService $lifecycle, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'min:10', 'max:1000', 'not_regex:/^\s*$/'],
        ]);

        try {
            $session = $lifecycle->approveLatePayment($uuid, $request->user(), $data['note']);
            $activity->log(
                'bitcoin.collection.late_payment_approved',
                $request->user(),
                'A late Bitcoin collection payment was approved after operational review.',
                [
                    'collection_session_uuid' => $session->uuid,
                    'owner_user_id' => $session->owner_user_id,
                    'network' => $session->network,
                    'source' => $session->source,
                    'credited_amount_sats' => (int) $session->deposits()->where('status', 'credited')->whereNotNull('credited_at')->sum('amount_sats'),
                    'review_note' => trim($data['note']),
                ],
                $request,
            );

            return response()->json(['success' => true, 'data' => $this->present($session)]);
        } catch (ConflictHttpException $exception) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'collection_review_conflict',
                'message' => $exception->getMessage(),
            ]], 409);
        } catch (HttpExceptionInterface $exception) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'collection_review_unavailable',
                'message' => $exception->getMessage(),
            ]], $exception->getStatusCode());
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'error' => [
                'code' => 'collection_review_failed',
                'message' => 'The late Bitcoin collection payment could not be approved.',
            ]], 503);
        }
    }

    private function present(BitcoinCollectionSession $session): array
    {
        return [
            'id' => $session->uuid,
            'owner_user_id' => $session->owner_user_id,
            'owner_email' => $session->owner?->email,
            'developer_app_id' => $session->developer_app_id,
            'source' => $session->source,
            'network' => $session->network,
            'status' => $session->status,
            'currency' => $session->currency,
            'requested_amount_minor' => (int) $session->requested_amount_minor,
            'fee_amount_minor' => (int) $session->fee_amount_minor,
            'total_amount_minor' => (int) $session->total_amount_minor,
            'requested_amount_sats' => (int) $session->requested_amount_sats,
            'fee_amount_sats' => (int) $session->fee_amount_sats,
            'total_amount_sats' => (int) $session->total_amount_sats,
            'credited_amount_sats' => (int) ($session->credited_amount_sats ?? $session->deposits()->where('status', 'credited')->whereNotNull('credited_at')->sum('amount_sats')),
            'pending_amount_sats' => (int) ($session->pending_amount_sats ?? $session->deposits()->whereIn('status', ['detected', 'confirming', 'confirmed'])->whereNull('credited_at')->sum('amount_sats')),
            'address' => $session->walletAddress?->address,
            'reference' => $session->reference,
            'first_payment_detected_at' => $session->first_payment_detected_at?->toIso8601String(),
            'expires_at' => $session->expires_at?->toIso8601String(),
            'completed_at' => $session->completed_at?->toIso8601String(),
            'fee_settled_at' => $session->fee_settled_at?->toIso8601String(),
            'reviewed_at' => $session->reviewed_at?->toIso8601String(),
            'reviewed_by' => $session->reviewed_by,
            'review_note' => $session->review_note,
        ];
    }
}
