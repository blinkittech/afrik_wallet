<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerKycDocument;
use App\Models\CustomerKycProfile;
use App\Models\CustomerKycReview;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerKycController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['submitted', 'under_review', 'additional_information_required', 'verified', 'rejected', 'suspended', 'revoked'])]]);
        $query = CustomerKycProfile::query()->with(['user:uuid,name,email', 'documents'])->latest('submitted_at')->latest('id');
        if (! empty($data['status'])) $query->where('status', $data['status']);
        $items = $query->paginate(min(50, max(1, (int) $request->query('per_page', 25))))
            ->through(fn (CustomerKycProfile $profile) => $this->present($profile));
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function show(int $profile): JsonResponse
    {
        $record = CustomerKycProfile::query()->with(['user:uuid,name,email', 'user.profile', 'documents', 'reviewer:uuid,name,email', 'reviews.reviewer:uuid,name,email'])->findOrFail($profile);
        return response()->json(['success' => true, 'data' => $this->present($record, true)]);
    }

    public function startReview(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $record = DB::transaction(function () use ($request, $profile, $activity): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless($record->status === CustomerKycProfile::STATUS_SUBMITTED, 409, 'Only submitted KYC profiles can enter review.');
            $record->forceFill(['status' => CustomerKycProfile::STATUS_UNDER_REVIEW])->save();
            $this->reviewEvent($record, $request->user(), 'review_started');
            $activity->log('customer_kyc.review_started', $request->user(), 'Customer KYC review started.', ['kyc_reference' => $record->reference], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'KYC review started.', 'data' => $this->present($record)]);
    }

    public function requestInformation(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string', 'min:10', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless(in_array($record->status, [CustomerKycProfile::STATUS_SUBMITTED, CustomerKycProfile::STATUS_UNDER_REVIEW, CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED], true), 409, 'This KYC profile is not awaiting review.');
            $record->forceFill(['status' => CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED, 'additional_information_request' => $data['request'], 'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now()])->save();
            $this->reviewEvent($record, $request->user(), 'information_requested', $data['request']);
            $activity->log('customer_kyc.information_requested', $request->user(), 'Additional KYC information requested.', ['kyc_reference' => $record->reference], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Additional information requested.', 'data' => $this->present($record)]);
    }

    public function approve(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['review_notes' => ['nullable', 'string', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless(in_array($record->status, [CustomerKycProfile::STATUS_SUBMITTED, CustomerKycProfile::STATUS_UNDER_REVIEW], true), 409, 'Only submitted or under-review KYC profiles can be approved.');
            $latestIds = $record->documents()->selectRaw('MAX(id)')->groupBy('document_type');
            $latest = $record->documents()->whereIn('id', $latestIds)->get();
            $pending = $latest->contains(fn ($doc) => $doc->verification_status === CustomerKycDocument::STATUS_PENDING);
            abort_if($pending, 409, 'Review all latest uploaded documents before approving KYC.');
            $acceptedTypes = $latest->where('verification_status', CustomerKycDocument::STATUS_ACCEPTED)->pluck('document_type')->all();
            foreach (config('customer_kyc.required_document_groups', [['national_id', 'passport'], ['proof_of_address']]) as $group) {
                abort_unless(count(array_intersect($group, $acceptedTypes)) > 0, 409, 'Required identity and address documents must be accepted before approval.');
            }
            $record->forceFill(['status' => CustomerKycProfile::STATUS_VERIFIED, 'verified_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $request->user()->getKey(), 'review_notes' => $data['review_notes'] ?? null, 'rejection_reason' => null])->save();
            $this->reviewEvent($record, $request->user(), 'approved', $data['review_notes'] ?? null);
            $activity->log('customer_kyc.approved', $request->user(), 'Customer KYC was approved.', ['kyc_reference' => $record->reference], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Customer KYC verified.', 'data' => $this->present($record)]);
    }

    public function reject(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless(in_array($record->status, [CustomerKycProfile::STATUS_SUBMITTED, CustomerKycProfile::STATUS_UNDER_REVIEW, CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED], true), 409, 'This KYC profile cannot be rejected in its current state.');
            $record->forceFill(['status' => CustomerKycProfile::STATUS_REJECTED, 'reviewed_at' => now(), 'reviewed_by' => $request->user()->getKey(), 'rejection_reason' => $data['reason'], 'verified_at' => null])->save();
            $this->reviewEvent($record, $request->user(), 'rejected', $data['reason']);
            $activity->log('customer_kyc.rejected', $request->user(), 'Customer KYC was rejected.', ['kyc_reference' => $record->reference], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Customer KYC rejected.', 'data' => $this->present($record)]);
    }


    public function suspend(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless($record->status === CustomerKycProfile::STATUS_VERIFIED, 409, 'Only verified KYC profiles can be suspended.');
            $record->forceFill([
                'status_before_suspension' => $record->status,
                'status' => CustomerKycProfile::STATUS_SUSPENDED,
                'suspended_at' => now(),
                'suspended_by' => $request->user()->getKey(),
                'suspension_reason' => $data['reason'],
            ])->save();
            $this->reviewEvent($record, $request->user(), 'suspended', $data['reason']);
            $activity->log('customer_kyc.suspended', $request->user(), 'Customer KYC verification was suspended.', ['kyc_reference' => $record->reference, 'reason' => $data['reason']], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Customer KYC verification suspended.', 'data' => $this->present($record)]);
    }

    public function reinstate(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless(in_array($record->status, [CustomerKycProfile::STATUS_SUSPENDED, CustomerKycProfile::STATUS_REVOKED], true), 409, 'Only suspended or revoked KYC profiles can be reinstated.');
            $restore = $record->verified_at !== null
                ? CustomerKycProfile::STATUS_VERIFIED
                : CustomerKycProfile::STATUS_UNDER_REVIEW;
            $record->forceFill([
                'status' => $restore,
                'status_before_suspension' => null,
                'suspended_at' => null,
                'suspended_by' => null,
                'suspension_reason' => null,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->getKey(),
            ])->save();
            $this->reviewEvent($record, $request->user(), 'reinstated', $data['reason'], ['restored_status' => $restore]);
            $activity->log('customer_kyc.reinstated', $request->user(), 'Customer KYC suspension was lifted.', ['kyc_reference' => $record->reference, 'reason' => $data['reason'], 'restored_status' => $restore], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Customer KYC suspension lifted.', 'data' => $this->present($record)]);
    }

    public function revoke(Request $request, int $profile, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:5000']]);
        $record = DB::transaction(function () use ($request, $profile, $activity, $data): CustomerKycProfile {
            $record = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $record);
            abort_unless(in_array($record->status, [CustomerKycProfile::STATUS_VERIFIED, CustomerKycProfile::STATUS_SUSPENDED], true), 409, 'Only verified or suspended KYC profiles can be revoked.');
            $record->forceFill([
                'status' => CustomerKycProfile::STATUS_REVOKED,
                'revoked_at' => now(),
                'revoked_by' => $request->user()->getKey(),
                'revocation_reason' => $data['reason'],
                'status_before_suspension' => null,
            ])->save();
            $this->reviewEvent($record, $request->user(), 'revoked', $data['reason']);
            $activity->log('customer_kyc.revoked', $request->user(), 'Customer KYC verification was revoked.', ['kyc_reference' => $record->reference, 'reason' => $data['reason']], $request);
            return $record->fresh(['user', 'documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Customer KYC verification revoked.', 'data' => $this->present($record)]);
    }

    public function reviewDocument(Request $request, int $profile, int $document, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['accepted', 'rejected'])], 'notes' => ['nullable', 'string', 'max:3000']]);
        $record = DB::transaction(function () use ($request, $profile, $document, $activity, $data): CustomerKycDocument {
            $kycProfile = CustomerKycProfile::query()->whereKey($profile)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnProfile($request, $kycProfile);
            abort_unless(in_array($kycProfile->status, [CustomerKycProfile::STATUS_SUBMITTED, CustomerKycProfile::STATUS_UNDER_REVIEW], true), 409, 'Documents can only be reviewed while the KYC profile is submitted or under review.');
            $item = CustomerKycDocument::query()->where('kyc_profile_id', $kycProfile->getKey())->whereKey($document)->lockForUpdate()->firstOrFail();
            $item->forceFill(['verification_status' => $data['decision'], 'reviewed_by' => $request->user()->getKey(), 'reviewed_at' => now(), 'review_notes' => $data['notes'] ?? null])->save();
            $this->reviewEvent($item->profile, $request->user(), 'document_'.$data['decision'], $data['notes'], ['document_id' => $item->getKey(), 'document_type' => $item->document_type]);
            $activity->log('customer_kyc.document_reviewed', $request->user(), 'A customer KYC document was reviewed.', ['kyc_reference' => $item->profile->reference, 'document_id' => $item->getKey(), 'decision' => $data['decision']], $request);
            return $item->fresh();
        }, 3);
        return response()->json(['success' => true, 'message' => 'Document review saved.', 'data' => ['id' => $record->getKey(), 'verification_status' => $record->verification_status, 'reviewed_at' => $record->reviewed_at?->toISOString()]]);
    }

    public function downloadDocument(Request $request, int $profile, int $document, ActivityLogger $activity): StreamedResponse
    {
        $item = CustomerKycDocument::query()
            ->where('kyc_profile_id', $profile)
            ->findOrFail($document);

        abort_if(
            $item->storage_disk === 'public'
                || config("filesystems.disks.{$item->storage_disk}.visibility") === 'public',
            404
        );
        abort_unless(
            Storage::disk($item->storage_disk)->exists($item->storage_path),
            404,
            'KYC document not found.'
        );

        $activity->log(
            'customer_kyc.document_downloaded',
            $request->user(),
            'Administrator downloaded a customer KYC document.',
            [
                'kyc_profile_id' => $profile,
                'document_id' => $item->getKey(),
                'document_type' => $item->document_type,
            ],
            $request
        );

        return Storage::disk($item->storage_disk)->download($item->storage_path, $item->original_filename, [
            'Content-Type' => $item->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    // private function assertNotOwnProfile(Request $request, CustomerKycProfile $profile): void
    // {
    //     abort_if(
    //         (string) $profile->user_id === (string) $request->user()->getKey(),
    //         403,
    //         'Administrators cannot review or change the status of their own KYC profile.'
    //     );
    // }

    private function reviewEvent(CustomerKycProfile $profile, $reviewer, string $action, ?string $notes = null, array $metadata = []): void
    {
        CustomerKycReview::query()->create(['kyc_profile_id' => $profile->getKey(), 'reviewed_by' => $reviewer->getKey(), 'action' => $action, 'notes' => $notes, 'metadata' => $metadata ?: null]);
    }

    private function present(CustomerKycProfile $profile, bool $includeReviews = false): array
    {
        $result = [
            'id' => $profile->getKey(), 'reference' => $profile->reference, 'status' => $profile->status,
            'legal_name' => $profile->legal_name, 'date_of_birth' => $profile->date_of_birth,
            'nationality' => $profile->nationality, 'residence_country' => $profile->residence_country,
            'identity_document_type' => $profile->identity_document_type,
            'submitted_at' => $profile->submitted_at?->toISOString(), 'verified_at' => $profile->verified_at?->toISOString(),
            'review_notes' => $profile->review_notes, 'rejection_reason' => $profile->rejection_reason,
            'additional_information_request' => $profile->additional_information_request, 'additional_information_response' => $profile->additional_information_response,
            'user' => $profile->relationLoaded('user') && $profile->user ? ['uuid' => $profile->user->getKey(), 'name' => $profile->user->name, 'email' => $profile->user->email, 'phone' => $profile->user->profile?->phone_e164] : null,
            'documents' => $profile->relationLoaded('documents') ? $profile->documents->map(fn ($doc) => ['id' => $doc->getKey(), 'document_type' => $doc->document_type, 'original_filename' => $doc->original_filename, 'mime_type' => $doc->mime_type, 'size_bytes' => $doc->size_bytes, 'verification_status' => $doc->verification_status, 'review_notes' => $doc->review_notes])->values() : [],
        ];
        if ($includeReviews && $profile->relationLoaded('reviews')) $result['reviews'] = $profile->reviews->map(fn ($review) => ['action' => $review->action, 'notes' => $review->notes, 'reviewer' => $review->reviewer?->name, 'created_at' => $review->created_at?->toISOString()])->values();
        return $result;
    }
}
