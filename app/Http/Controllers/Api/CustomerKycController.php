<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerKycDocument;
use App\Models\CustomerKycProfile;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Compliance\Kyc\CustomerKycService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CustomerKycController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $profile = $request->user()->kycProfile()->with(['documents:id,kyc_profile_id,document_type,original_filename,size_bytes,verification_status,reviewed_at,created_at'])->first();
        return response()->json(['success' => true, 'data' => ['kyc' => $this->present($profile)]]);
    }

    public function saveIdentity(Request $request, CustomerKycService $kyc, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'min:3', 'max:255'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:today'],
            'nationality' => ['required', 'string', 'size:2'],
            'residence_country' => ['required', 'string', 'size:2'],
            'identity_document_type' => ['required', Rule::in(config('customer_kyc.identity_document_types', ['national_id', 'passport']))],
            'identity_document_number' => ['required', 'string', 'min:4', 'max:100'],
        ]);
        $data['nationality'] = strtoupper($data['nationality']);
        $data['residence_country'] = strtoupper($data['residence_country']);
        $profile = DB::transaction(function () use ($kyc, $request, $data, $activity): CustomerKycProfile {
            $profile = $kyc->saveIdentity($request->user(), $data);
            $activity->log('customer_kyc.identity_saved', $request->user(), 'Customer identity details were saved.', ['kyc_reference' => $profile->reference], $request);
            return $profile;
        }, 3);
        return response()->json(['success' => true, 'message' => 'Identity details saved securely.', 'data' => ['kyc' => $this->present($profile)]]);
    }

    public function uploadDocument(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate([
            'document_type' => ['required', Rule::in(config('customer_kyc.document_types', ['national_id', 'passport', 'proof_of_address']))],
            'document' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'mimetypes:image/jpeg,image/png,application/pdf',
                function ($attribute, $value, $fail): void {
                    $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($value->getRealPath());
                    if (! in_array($detectedMime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                        $fail('The uploaded document content must be a valid JPEG, PNG or PDF file.');
                    }
                },
                'max:'.(int) config('customer_kyc.max_file_size_kb', 10240),
            ],
        ]);
        $file = $data['document'];
        $disk = (string) config('customer_kyc.disk', 'local');
        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'private_storage_required',
                    'message' => 'KYC documents must use private storage.',
                ],
            ], 500);
        }
        $path = null;

        try {
            $document = DB::transaction(function () use ($request, $activity, $data, $file, $disk, &$path): CustomerKycDocument {
                $profile = $request->user()->kycProfile()->lockForUpdate()->firstOrFail();
                abort_if(in_array($profile->status, [CustomerKycProfile::STATUS_SUBMITTED, CustomerKycProfile::STATUS_UNDER_REVIEW, CustomerKycProfile::STATUS_VERIFIED, CustomerKycProfile::STATUS_SUSPENDED, CustomerKycProfile::STATUS_REVOKED], true), 409, 'Documents cannot be changed while this KYC profile is submitted, under review, verified or restricted.');

                $directory = 'customer-kyc/'.$request->user()->getKey().'/'.$profile->reference;
                $path = $file->store($directory, $disk);
                abort_if(! $path, 500, 'The document could not be stored securely.');

                $document = $profile->documents()->create([
                    'uploaded_by' => $request->user()->getKey(),
                    'document_type' => $data['document_type'],
                    'original_filename' => $this->safeOriginalFilename($file->getClientOriginalName()),
                    'storage_disk' => $disk,
                    'storage_path' => $path,
                    'mime_type' => $file->getMimeType(),
                    'size_bytes' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                    'verification_status' => CustomerKycDocument::STATUS_PENDING,
                ]);
                $activity->log('customer_kyc.document_uploaded', $request->user(), 'A customer KYC document was uploaded.', [
                    'kyc_reference' => $profile->reference,
                    'document_id' => $document->getKey(),
                    'document_type' => $document->document_type,
                ], $request);

                return $document;
            }, 1);
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk($disk)->delete($path);
            }
            throw $exception;
        }

        return response()->json(['success' => true, 'message' => 'Document uploaded for review.', 'data' => ['document' => $this->documentData($document)]], 201);
    }

    public function submitAdditionalInformation(Request $request, ActivityLogger $activity): JsonResponse
    {
        $data = $request->validate(['response' => ['required', 'string', 'min:5', 'max:5000']]);
        $profile = DB::transaction(function () use ($request, $data, $activity): CustomerKycProfile {
            $profile = CustomerKycProfile::query()
                ->where('user_id', $request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($profile->status === CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED, 409, 'No additional information has been requested for this KYC profile.');
            $profile->forceFill([
                'additional_information_response' => $data['response'],
                'additional_information_submitted_at' => now(),
                'status' => CustomerKycProfile::STATUS_SUBMITTED,
            ])->save();
            $activity->log('customer_kyc.additional_information_submitted', $request->user(), 'Customer submitted additional KYC information.', ['kyc_reference' => $profile->reference], $request);
            return $profile->fresh(['documents']);
        }, 3);
        return response()->json(['success' => true, 'message' => 'Additional information submitted for review.', 'data' => ['kyc' => $this->present($profile)]]);
    }

    public function submit(Request $request, CustomerKycService $kyc, ActivityLogger $activity): JsonResponse
    {
        $profile = DB::transaction(function () use ($kyc, $request, $activity): CustomerKycProfile {
            $profile = $kyc->submit($request->user());
            $activity->log('customer_kyc.submitted', $request->user(), 'Customer KYC profile submitted for review.', ['kyc_reference' => $profile->reference], $request);
            return $profile;
        }, 3);
        return response()->json(['success' => true, 'message' => 'KYC submitted for review.', 'data' => ['kyc' => $this->present($profile)]]);
    }

    private function safeOriginalFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $filename) ?? '';
        $filename = trim($filename);

        return mb_substr($filename !== '' ? $filename : 'document', 0, 255);
    }

    private function present(?CustomerKycProfile $profile): array
    {
        if (! $profile) return ['status' => 'not_started', 'verified' => false, 'profile' => null, 'documents' => []];
        return [
            'reference' => $profile->reference,
            'status' => $profile->status,
            'verified' => $profile->isVerified(),
            'legal_name' => $profile->legal_name,
            'date_of_birth' => $profile->date_of_birth,
            'nationality' => $profile->nationality,
            'residence_country' => $profile->residence_country,
            'identity_document_type' => $profile->identity_document_type,
            'submitted_at' => $profile->submitted_at?->toISOString(),
            'verified_at' => $profile->verified_at?->toISOString(),
            'review_notes' => $profile->review_notes,
            'rejection_reason' => $profile->rejection_reason,
            'additional_information_request' => $profile->additional_information_request,
            'additional_information_response' => $profile->additional_information_response,
            'documents' => $profile->relationLoaded('documents') ? $profile->documents->map(fn ($document) => $this->documentData($document))->values() : [],
        ];
    }

    private function documentData(CustomerKycDocument $document): array
    {
        return [
            'id' => $document->getKey(), 'document_type' => $document->document_type,
            'original_filename' => $document->original_filename, 'size_bytes' => $document->size_bytes,
            'verification_status' => $document->verification_status,
            'reviewed_at' => $document->reviewed_at?->toISOString(),
            'created_at' => $document->created_at?->toISOString(),
        ];
    }
}
