<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeveloperAccount;
use App\Models\DeveloperComplianceApplication;
use App\Models\DeveloperComplianceDocument;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DeveloperComplianceController extends Controller
{
    private const ACTIVE_APPLICATION_STATUSES = [
        DeveloperComplianceApplication::STATUS_SUBMITTED,
        DeveloperComplianceApplication::STATUS_UNDER_REVIEW,
        DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
    ];

    private const DOCUMENT_TYPES = [
        'identity_document', 'business_registration', 'proof_of_address',
        'proof_of_business_address', 'business_licence', 'source_of_funds',
        'other_supporting_document',
    ];

    public function show(Request $request): JsonResponse
    {
        $account = DeveloperAccount::query()
            ->where('user_id', $request->user()->getKey())
            ->with(['latestApplication.documents'])
            ->first();

        if (! $account) {
            return response()->json(['success' => true, 'data' => ['developer_mode_active' => false, 'application' => null]]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'developer_mode_active' => $account->isActive(),
                'live_access_status' => $account->live_access_status,
                'application' => $account->latestApplication ? $this->presentApplication($account->latestApplication) : null,
            ],
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'applicant_type' => ['required', Rule::in([
                DeveloperComplianceApplication::APPLICANT_INDIVIDUAL,
                DeveloperComplianceApplication::APPLICANT_BUSINESS,
            ])],
            'business_name' => ['nullable', 'required_if:applicant_type,business', 'string', 'max:180'],
            'business_type' => ['nullable', 'required_if:applicant_type,business', 'string', 'max:120'],
            'registration_status' => ['nullable', 'required_if:applicant_type,business', 'string', 'max:50'],
            'registration_number' => ['nullable', 'string', 'max:120'],
            'registration_country' => ['nullable', 'required_if:applicant_type,business', 'string', 'max:120'],
            'operating_country' => ['required', 'string', 'max:120'],
            'website' => ['nullable', 'url', 'max:255'],
            'contact_phone' => ['required', 'string', 'max:40'],
            'business_description' => ['required', 'string', 'min:50', 'max:5000'],
            'intended_use_case' => ['required', 'string', 'min:50', 'max:5000'],
            'expected_monthly_volume' => ['required', 'string', 'max:100'],
            'operating_countries' => ['required', 'array', 'min:1', 'max:50'],
            'operating_countries.*' => ['required', 'string', 'max:120'],
            'target_user_types' => ['required', 'array', 'min:1', 'max:20'],
            'target_user_types.*' => ['required', 'string', 'max:120'],
            'requested_services' => ['required', 'array', 'min:1', 'max:20'],
            'requested_services.*' => ['required', 'string', 'max:120'],
            'compliance_answers' => ['required', 'array', 'min:1'],
            'compliance_answers.*' => ['required', 'string', 'max:2000'],
            'terms_accepted' => ['required', 'accepted'],
        ]);

        $user = $request->user();
        $application = DB::transaction(function () use ($user, $data, $activity, $request): DeveloperComplianceApplication {
            $account = DeveloperAccount::query()
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $account || ! $account->isActive()) {
                throw ValidationException::withMessages(['developer_mode' => 'Activate Developer Mode before applying for live API access.']);
            }
            if ($account->applications()->whereIn('status', self::ACTIVE_APPLICATION_STATUSES)->exists()) {
                throw ValidationException::withMessages(['application' => 'An application is already awaiting review or additional information.']);
            }

            $application = $account->applications()->create([
                'applicant_type' => $data['applicant_type'],
                'business_name' => $data['business_name'] ?? null,
                'business_type' => $data['business_type'] ?? null,
                'business_registration_status' => $data['registration_status'] ?? 'not_registered',
                'business_registration_number' => $data['registration_number'] ?? null,
                'registration_country' => $data['registration_country'] ?? null,
                'operating_country' => $data['operating_country'],
                'website' => $data['website'] ?? null,
                'contact_phone' => $data['contact_phone'],
                'business_description' => $data['business_description'],
                'intended_use_case' => $data['intended_use_case'],
                'expected_monthly_volume' => $data['expected_monthly_volume'],
                'operating_countries' => array_values(array_unique($data['operating_countries'])),
                'target_user_types' => array_values(array_unique($data['target_user_types'])),
                'requested_services' => array_values(array_unique($data['requested_services'])),
                'compliance_answers' => $data['compliance_answers'],
                'status' => DeveloperComplianceApplication::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'terms_accepted_at' => now(),
            ]);

            $account->forceFill([
                'live_access_status' => DeveloperAccount::LIVE_PENDING,
                'live_requested_at' => now(),
                'live_reviewed_at' => null,
                'live_reviewed_by' => null,
                'live_rejection_reason' => null,
            ])->save();

            $activity->log('developer.compliance.application_submitted', $user,
                'Developer live API compliance application submitted.', [
                    'application_id' => $application->getKey(),
                    'application_reference' => $application->reference,
                    'applicant_type' => $application->applicant_type,
                    'operating_country' => $application->operating_country,
                    'requested_services' => $application->requested_services,
                ], $request);

            return $application;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Your live API compliance application has been submitted. Sandbox access remains available while it is reviewed.',
            'data' => $this->presentApplication($application->load('documents')),
        ], 201);
    }

    public function submitAdditionalInformation(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['response' => ['required', 'string', 'min:20', 'max:5000']]);
        $user = $request->user();

        $application = DB::transaction(function () use ($user, $data, $activity, $request): DeveloperComplianceApplication {
            $account = DeveloperAccount::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            if (! $account->isActive()) {
                throw ValidationException::withMessages(['developer_mode' => 'An active Developer Mode account is required.']);
            }

            $application = $account->applications()
                ->where('status', DeveloperComplianceApplication::STATUS_ADDITIONAL_INFORMATION_REQUIRED)
                ->latest('id')
                ->lockForUpdate()
                ->firstOrFail();

            $application->forceFill([
                'additional_information_response' => $data['response'],
                'additional_information_submitted_at' => now(),
                'status' => DeveloperComplianceApplication::STATUS_UNDER_REVIEW,
            ])->save();
            $account->forceFill(['live_access_status' => DeveloperAccount::LIVE_UNDER_REVIEW])->save();

            $activity->log('developer.compliance.additional_information_submitted', $user,
                'Applicant submitted the additional information requested for live API review.', [
                    'application_id' => $application->getKey(),
                    'application_reference' => $application->reference,
                ], $request);

            return $application;
        }, 3);

        return response()->json(['success' => true, 'message' => 'Additional information submitted for review.', 'data' => $this->presentApplication($application)]);
    }

    public function uploadDocument(Request $request, ActivityLogger $activity): JsonResponse
    {
        $user = $request->user();
        $account = DeveloperAccount::query()->where('user_id', $user->getKey())->where('status', DeveloperAccount::STATUS_ACTIVE)->first();
        if (! $account) {
            return response()->json(['success' => false, 'error' => ['code' => 'developer_mode_required', 'message' => 'An active Developer Mode account is required.']], 403);
        }

        $application = $account->latestApplication()->first();
        if (! $application) {
            return response()->json(['success' => false, 'error' => ['code' => 'application_not_found', 'message' => 'Submit a compliance application before uploading documents.']], 404);
        }
        if (! in_array($application->status, self::ACTIVE_APPLICATION_STATUSES, true)) {
            return response()->json(['success' => false, 'error' => ['code' => 'application_not_open', 'message' => 'Documents cannot be uploaded at the current application stage.']], 409);
        }

        $data = $request->validate([
            'document_type' => ['required', 'string', Rule::in(self::DOCUMENT_TYPES)],
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png',
                function ($attribute, $value, $fail): void {
                    $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($value->getRealPath());
                    if (! in_array($detectedMime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                        $fail('The uploaded document content must be a valid PDF, JPEG or PNG file.');
                    }
                },
                'max:'.(int) config('developer_compliance.max_file_size_kb', 10240)],
        ]);

        $file = $data['document'];
        $disk = (string) config('developer_compliance.disk', 'local');
        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            return response()->json(['success' => false, 'error' => ['code' => 'private_storage_required', 'message' => 'Compliance documents must use private storage.']], 500);
        }

        $directory = 'developer-compliance/'.$application->reference;
        $filename = (string) str()->uuid().'.'.$file->extension();
        $storagePath = Storage::disk($disk)->putFileAs($directory, $file, $filename);
        if (! $storagePath) {
            return response()->json(['success' => false, 'error' => ['code' => 'document_storage_failed', 'message' => 'The document could not be stored.']], 503);
        }

        try {
            $document = DB::transaction(function () use ($application, $user, $data, $file, $disk, $storagePath): DeveloperComplianceDocument {
                $lockedApplication = DeveloperComplianceApplication::query()->whereKey($application->getKey())->lockForUpdate()->firstOrFail();
                if (! in_array($lockedApplication->status, self::ACTIVE_APPLICATION_STATUSES, true)) {
                    throw ValidationException::withMessages(['application' => 'Documents cannot be uploaded at the current application stage.']);
                }

                return DeveloperComplianceDocument::query()->create([
                    'application_id' => $lockedApplication->getKey(),
                    'uploaded_by' => $user->getKey(),
                    'document_type' => $data['document_type'],
                    'original_filename' => $this->safeOriginalFilename($file->getClientOriginalName()),
                    'storage_disk' => $disk,
                    'storage_path' => $storagePath,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                    'verification_status' => DeveloperComplianceDocument::STATUS_PENDING,
                ]);
            }, 3);
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($storagePath);
            throw $exception;
        }

        $activity->log('developer.compliance.document_uploaded', $user, 'Uploaded a compliance document.', [
            'document_id' => $document->getKey(),
            'application_reference' => $application->reference,
            'document_type' => $document->document_type,
            'mime_type' => $document->mime_type,
            'size_bytes' => $document->size_bytes,
            'sha256' => $document->sha256,
        ], $request);

        return response()->json(['success' => true, 'message' => 'Compliance document uploaded.', 'data' => $this->presentDocument($document)], 201);
    }

    public function downloadDocument(Request $request, DeveloperComplianceDocument $document, ActivityLogger $activity): StreamedResponse
    {
        $document->loadMissing('application.developerAccount');
        abort_unless((string) $document->application->developerAccount->user_id === (string) $request->user()->getKey(), 403);
        abort_if(
            $document->storage_disk === 'public'
                || config("filesystems.disks.{$document->storage_disk}.visibility") === 'public',
            404
        );
        abort_unless(Storage::disk($document->storage_disk)->exists($document->storage_path), 404);

        $activity->log('developer.compliance.document_downloaded', $request->user(), 'Downloaded a compliance document.', [
            'document_id' => $document->getKey(),
            'application_reference' => $document->application->reference,
            'document_type' => $document->document_type,
        ], $request);

        return Storage::disk($document->storage_disk)->download($document->storage_path, $document->original_filename, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    private function safeOriginalFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $filename) ?? '';
        $filename = trim($filename);

        return mb_substr($filename !== '' ? $filename : 'document', 0, 255);
    }

    private function presentApplication(DeveloperComplianceApplication $application): array
    {
        return [
            'id' => $application->getKey(),
            'reference' => $application->reference,
            'applicant_type' => $application->applicant_type,
            'business_name' => $application->business_name,
            'business_type' => $application->business_type,
            'business_registration_status' => $application->business_registration_status,
            'business_registration_number' => $application->business_registration_number,
            'registration_country' => $application->registration_country,
            'operating_country' => $application->operating_country,
            'website' => $application->website,
            'contact_phone' => $application->contact_phone,
            'business_description' => $application->business_description,
            'intended_use_case' => $application->intended_use_case,
            'expected_monthly_volume' => $application->expected_monthly_volume,
            'operating_countries' => $application->operating_countries,
            'target_user_types' => $application->target_user_types,
            'requested_services' => $application->requested_services,
            'compliance_answers' => $application->compliance_answers,
            'status' => $application->status,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'review_notes' => $application->review_notes,
            'rejection_reason' => $application->rejection_reason,
            'additional_information_request' => $application->additional_information_request,
            'additional_information_response' => $application->additional_information_response,
            'additional_information_requested_at' => $application->additional_information_requested_at?->toIso8601String(),
            'additional_information_submitted_at' => $application->additional_information_submitted_at?->toIso8601String(),
            'documents' => $application->relationLoaded('documents') ? $application->documents->map(fn (DeveloperComplianceDocument $document) => $this->presentDocument($document))->all() : [],
        ];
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
