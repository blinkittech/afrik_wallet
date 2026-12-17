<?php

namespace App\Middleware\Compliance\Kyc;

use App\Models\CustomerKycProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerKycService
{
    public function saveIdentity(User $user, array $data): CustomerKycProfile
    {
        return DB::transaction(function () use ($user, $data): CustomerKycProfile {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $profile = CustomerKycProfile::query()->where('user_id', $user->getKey())->lockForUpdate()->first()
                ?? new CustomerKycProfile(['user_id' => $user->getKey()]);
            $previousStatus = $profile->status;
            if ($profile->exists && $profile->status === CustomerKycProfile::STATUS_VERIFIED) {
                throw ValidationException::withMessages(['kyc' => 'A verified identity profile cannot be edited. Contact support to request a correction.']);
            }
            if ($profile->exists && ! in_array($profile->status, [CustomerKycProfile::STATUS_DRAFT, CustomerKycProfile::STATUS_REJECTED, CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED], true)) {
                throw ValidationException::withMessages(['kyc' => 'Your KYC profile is currently being reviewed and cannot be edited.']);
            }
            $profile->fill($data);
            $profile->status = CustomerKycProfile::STATUS_DRAFT;
            if ($previousStatus === CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED) {
                $profile->additional_information_submitted_at = now();
            }
            $profile->save();
            return $profile->fresh(['documents']);
        }, 3);
    }

    public function submit(User $user): CustomerKycProfile
    {
        return DB::transaction(function () use ($user): CustomerKycProfile {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $profile = CustomerKycProfile::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            if (! $user->hasVerifiedEmail() || ! $user->hasCompletedProfile()) {
                throw ValidationException::withMessages(['account' => 'Verify your email and complete your account profile before submitting KYC.']);
            }
            if (! $profile->legal_name || ! $profile->date_of_birth || ! $profile->nationality || ! $profile->residence_country || ! $profile->identity_document_type || ! $profile->identity_document_number) {
                throw ValidationException::withMessages(['identity' => 'Complete all required identity details before submitting KYC.']);
            }
            $uploadedTypes = $profile->documents()->pluck('document_type')->unique()->all();
            foreach (config('customer_kyc.required_document_groups', [['national_id', 'passport'], ['proof_of_address']]) as $group) {
                if (count(array_intersect($group, $uploadedTypes)) === 0) {
                    throw ValidationException::withMessages(['documents' => 'Upload all required identity and address document types before submitting KYC.']);
                }
            }
            if (! in_array($profile->status, [CustomerKycProfile::STATUS_DRAFT, CustomerKycProfile::STATUS_REJECTED, CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED], true)) {
                throw ValidationException::withMessages(['kyc' => 'This KYC profile cannot be submitted in its current state.']);
            }
            $profile->forceFill([
                'status' => CustomerKycProfile::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'additional_information_submitted_at' => $profile->status === CustomerKycProfile::STATUS_ADDITIONAL_INFORMATION_REQUIRED ? now() : $profile->additional_information_submitted_at,
                'rejection_reason' => null,
            ])->save();
            return $profile->fresh(['documents']);
        }, 3);
    }
}
