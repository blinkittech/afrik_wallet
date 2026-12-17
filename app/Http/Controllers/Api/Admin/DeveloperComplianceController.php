<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeveloperAccount;
use App\Models\DeveloperComplianceApplication;
use App\Models\DeveloperComplianceDocument;
use App\Services\Activity\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeveloperComplianceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([
                DeveloperComplianceApplication::STATUS_SUBMITTED,
                DeveloperComplianceApplication::STATUS_UNDER_REVIEW,
                DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
                DeveloperComplianceApplication::STATUS_APPROVED,
                DeveloperComplianceApplication::STATUS_REJECTED,
                DeveloperComplianceApplication::STATUS_WITHDRAWN,
            ])],
            'q' => ['nullable', 'string', 'max:150'],
        ]);

        $query = DeveloperComplianceApplication::query()
            ->with(['developerAccount.user:uuid,name,email'])
            ->withCount('documents')
            ->latest('submitted_at')
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $term = trim($filters['q']);
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('reference', 'ilike', '%'.$term.'%')
                    ->orWhere('business_name', 'ilike', '%'.$term.'%')
                    ->orWhere('contact_phone', 'ilike', '%'.$term.'%')
                    ->orWhereHas('developerAccount.user', function (Builder $userQuery) use ($term): void {
                        $userQuery->where('name', 'ilike', '%'.$term.'%')
                            ->orWhere('email', 'ilike', '%'.$term.'%');
                    });
            });
        }

        $applications = $query->paginate(min(50, max(1, (int) $request->query('per_page', 25))))
            ->through(fn (DeveloperComplianceApplication $application) => $this->present($application));

        return response()->json(['success' => true, 'data' => $applications]);
    }

    public function show(int $application): JsonResponse
    {
        $record = DeveloperComplianceApplication::query()
            ->with([
                'developerAccount.user.profile',
                'reviewer:uuid,name,email',
                'documents.uploadedBy:uuid,name,email',
                'documents.reviewer:uuid,name,email',
            ])
            ->whereKey($application)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->present($record, true)]);
    }

    public function startReview(Request $request, int $application, ActivityLogger $activity): JsonResponse
    {
        $record = DB::transaction(function () use ($request, $application, $activity): DeveloperComplianceApplication {
            $locked = DeveloperComplianceApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === DeveloperComplianceApplication::STATUS_SUBMITTED, 409, 'Only submitted applications can be moved into review.');
            $account = DeveloperAccount::query()->whereKey($locked->developer_account_id)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnApplication($request, $account);
            $before = ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status];

            $locked->forceFill(['status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW])->save();
            $account->forceFill(['live_access_status' => DeveloperAccount::LIVE_UNDER_REVIEW])->save();

            $activity->log('developer.compliance.application_review_started', $request->user(), 'Started review of a developer live API application.', [
                'application_id' => $locked->getKey(), 'application_reference' => $locked->reference,
                'before' => $before,
                'after' => ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status],
            ], $request);

            return $locked->fresh(['developerAccount.user']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'The application is now under review.', 'data' => $this->present($record)]);
    }

    public function requestInformation(Request $request, int $application, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string', 'min:10', 'max:5000']]);

        $record = DB::transaction(function () use ($request, $application, $activity, $data): DeveloperComplianceApplication {
            $locked = DeveloperComplianceApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, [
                DeveloperComplianceApplication::STATUS_SUBMITTED,
                DeveloperComplianceApplication::STATUS_UNDER_REVIEW,
                DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
            ], true), 409, 'This application is no longer awaiting compliance review.');

            $account = DeveloperAccount::query()->whereKey($locked->developer_account_id)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnApplication($request, $account);
            $before = ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status];
            $locked->forceFill([
                'status' => DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
                'additional_information_request' => $data['request'],
                'additional_information_requested_at' => now(),
                'additional_information_submitted_at' => null,
                'additional_information_response' => null,
            ])->save();
            $account->forceFill(['live_access_status' => DeveloperAccount::LIVE_ADDITIONAL_INFORMATION_REQUIRED])->save();

            $activity->log('developer.compliance.additional_information_requested', $request->user(), 'Requested additional information for a developer live API application.', [
                'application_id' => $locked->getKey(),
                'application_reference' => $locked->reference,
                'before' => $before,
                'after' => ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status],
                'request' => $data['request'],
            ], $request);

            return $locked->fresh(['developerAccount.user']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'Additional information requested from the applicant.', 'data' => $this->present($record)]);
    }

    public function approve(Request $request, int $application, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['review_notes' => ['nullable', 'string', 'max:5000']]);

        $record = DB::transaction(function () use ($request, $application, $activity, $data): DeveloperComplianceApplication {
            $locked = DeveloperComplianceApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, [DeveloperComplianceApplication::STATUS_SUBMITTED, DeveloperComplianceApplication::STATUS_UNDER_REVIEW], true), 409, 'The application must be submitted or under review before approval.');

            $latestDocumentIds = $locked->documents()->selectRaw('MAX(id)')->groupBy('document_type');
            $pendingDocuments = $locked->documents()->whereIn('id', $latestDocumentIds)->where('verification_status', DeveloperComplianceDocument::STATUS_PENDING)->exists();
            $rejectedDocuments = $locked->documents()->whereIn('id', $latestDocumentIds)->where('verification_status', DeveloperComplianceDocument::STATUS_REJECTED)->exists();
            abort_if($pendingDocuments, 409, 'Review all uploaded compliance documents before approving this application.');
            abort_if($rejectedDocuments, 409, 'The application contains rejected documents. Request replacement documents before approval.');

            $account = DeveloperAccount::query()->whereKey($locked->developer_account_id)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnApplication($request, $account);
            abort_unless($account->isActive(), 409, 'A suspended Developer Mode account cannot receive live API approval.');
            $before = ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status];

            $locked->forceFill([
                'status' => DeveloperComplianceApplication::STATUS_APPROVED,
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->getKey(),
                'review_notes' => $data['review_notes'] ?? null,
                'rejection_reason' => null,
            ])->save();
            $account->forceFill([
                'live_access_status' => DeveloperAccount::LIVE_APPROVED,
                'live_reviewed_at' => now(),
                'live_reviewed_by' => $request->user()->getKey(),
                'live_rejection_reason' => null,
            ])->save();

            $activity->log('developer.compliance.application_approved', $request->user(), 'Approved developer live API access after compliance review.', [
                'application_id' => $locked->getKey(),
                'application_reference' => $locked->reference,
                'developer_account_id' => $account->getKey(),
                'developer_user_id' => $account->user_id,
                'before' => $before,
                'after' => ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status],
                'review_notes' => $data['review_notes'] ?? null,
            ], $request);

            return $locked->fresh(['developerAccount.user']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'Live API access has been approved.', 'data' => $this->present($record)]);
    }

    public function reject(Request $request, int $application, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:10', 'max:5000'],
            'review_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $record = DB::transaction(function () use ($request, $application, $activity, $data): DeveloperComplianceApplication {
            $locked = DeveloperComplianceApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, [
                DeveloperComplianceApplication::STATUS_SUBMITTED,
                DeveloperComplianceApplication::STATUS_UNDER_REVIEW,
                DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
            ], true), 409, 'This application can no longer be rejected.');

            $account = DeveloperAccount::query()->whereKey($locked->developer_account_id)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnApplication($request, $account);
            $before = ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status];
            $locked->forceFill([
                'status' => DeveloperComplianceApplication::STATUS_REJECTED,
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->getKey(),
                'review_notes' => $data['review_notes'] ?? null,
                'rejection_reason' => $data['rejection_reason'],
            ])->save();
            $account->forceFill([
                'live_access_status' => DeveloperAccount::LIVE_REJECTED,
                'live_reviewed_at' => now(),
                'live_reviewed_by' => $request->user()->getKey(),
                'live_rejection_reason' => $data['rejection_reason'],
            ])->save();

            $activity->log('developer.compliance.application_rejected', $request->user(), 'Rejected developer live API access after compliance review.', [
                'application_id' => $locked->getKey(),
                'application_reference' => $locked->reference,
                'developer_account_id' => $account->getKey(),
                'developer_user_id' => $account->user_id,
                'before' => $before,
                'after' => ['application_status' => $locked->status, 'live_access_status' => $account->live_access_status],
                'rejection_reason' => $data['rejection_reason'],
            ], $request);

            return $locked->fresh(['developerAccount.user']);
        }, 3);

        return response()->json(['success' => true, 'message' => 'The compliance application has been rejected.', 'data' => $this->present($record)]);
    }

    public function reviewDocument(Request $request, int $application, int $document, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'verification_status' => ['required', Rule::in([DeveloperComplianceDocument::STATUS_ACCEPTED, DeveloperComplianceDocument::STATUS_REJECTED])],
            'review_notes' => [Rule::requiredIf(fn () => $request->input('verification_status') === DeveloperComplianceDocument::STATUS_REJECTED), 'nullable', 'string', 'min:5', 'max:3000'],
        ]);

        $updated = DB::transaction(function () use ($request, $application, $document, $activity, $data): DeveloperComplianceDocument {
            $lockedApplication = DeveloperComplianceApplication::query()->whereKey($application)->lockForUpdate()->firstOrFail();
            $account = DeveloperAccount::query()->whereKey($lockedApplication->developer_account_id)->lockForUpdate()->firstOrFail();
            $this->assertNotOwnApplication($request, $account);
            abort_unless($lockedApplication->isPending(), 409, 'Documents can only be reviewed while the application is pending.');
            $lockedDocument = DeveloperComplianceDocument::query()->whereKey($document)->where('application_id', $lockedApplication->getKey())->lockForUpdate()->firstOrFail();
            $before = ['verification_status' => $lockedDocument->verification_status];
            $lockedDocument->forceFill([
                'verification_status' => $data['verification_status'],
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => now(),
                'review_notes' => $data['review_notes'] ?? null,
            ])->save();

            $activity->log('developer.compliance.document_reviewed', $request->user(), 'Reviewed a developer compliance document.', [
                'application_id' => $lockedApplication->getKey(),
                'application_reference' => $lockedApplication->reference,
                'document_id' => $lockedDocument->getKey(),
                'document_type' => $lockedDocument->document_type,
                'before' => $before,
                'after' => ['verification_status' => $lockedDocument->verification_status],
                'verification_status' => $lockedDocument->verification_status,
            ], $request);

            return $lockedDocument->fresh();
        }, 3);

        return response()->json(['success' => true, 'message' => 'Compliance document review saved.', 'data' => $this->presentDocument($updated)]);
    }

    public function downloadDocument(Request $request, int $application, int $document, ActivityLogger $activity): StreamedResponse
    {
        $record = DeveloperComplianceDocument::query()->where('application_id', $application)->whereKey($document)->firstOrFail();
        abort_if(
            $record->storage_disk === 'public'
                || config("filesystems.disks.{$record->storage_disk}.visibility") === 'public',
            404
        );
        abort_unless(Storage::disk($record->storage_disk)->exists($record->storage_path), 404);
        $activity->log('developer.compliance.document_downloaded', $request->user(), 'Administrator downloaded a compliance document.', [
            'application_id' => $application,
            'document_id' => $record->getKey(),
            'document_type' => $record->document_type,
        ], $request);

        return Storage::disk($record->storage_disk)->download($record->storage_path, $record->original_filename, [
            'Content-Type' => $record->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    private function assertNotOwnApplication(Request $request, DeveloperAccount $account): void
    {
        abort_if(
            (string) $account->user_id === (string) $request->user()->getKey(),
            403,
            'Administrators cannot review their own Developer compliance application.'
        );
    }

    private function present(DeveloperComplianceApplication $application, bool $detailed = false): array
    {
        $data = [
            'id' => $application->getKey(),
            'reference' => $application->reference,
            'status' => $application->status,
            'applicant_type' => $application->applicant_type,
            'business_name' => $application->business_name,
            'business_type' => $application->business_type,
            'operating_country' => $application->operating_country,
            'contact_phone' => $application->contact_phone,
            'expected_monthly_volume' => $application->expected_monthly_volume,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'documents_count' => $application->documents_count ?? $application->documents?->count(),
        ];

        if ($application->relationLoaded('developerAccount') && $application->developerAccount) {
            $data['developer'] = [
                'account_id' => $application->developerAccount->getKey(),
                'user_id' => $application->developerAccount->user_id,
                'name' => $application->developerAccount->user?->name,
                'email' => $application->developerAccount->user?->email,
            ];
        }

        if ($detailed) {
            $data = array_merge($data, [
                'business_registration_status' => $application->business_registration_status,
                'business_registration_number' => $application->business_registration_number,
                'registration_country' => $application->registration_country,
                'website' => $application->website,
                'business_description' => $application->business_description,
                'intended_use_case' => $application->intended_use_case,
                'operating_countries' => $application->operating_countries,
                'target_user_types' => $application->target_user_types,
                'requested_services' => $application->requested_services,
                'compliance_answers' => $application->compliance_answers,
                'review_notes' => $application->review_notes,
                'rejection_reason' => $application->rejection_reason,
                'additional_information_request' => $application->additional_information_request,
                'additional_information_response' => $application->additional_information_response,
                'documents' => $application->documents->map(fn (DeveloperComplianceDocument $document) => $this->presentDocument($document))->all(),
            ]);
        }

        return $data;
    }

    private function presentDocument(DeveloperComplianceDocument $document): array
    {
        return [
            'id' => $document->getKey(),
            'document_type' => $document->document_type,
            'original_filename' => $document->original_filename,
            'mime_type' => $document->mime_type,
            'size_bytes' => $document->size_bytes,
            'sha256' => $document->sha256,
            'verification_status' => $document->verification_status,
            'review_notes' => $document->review_notes,
            'reviewed_at' => $document->reviewed_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
        ];
    }
}
