<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CustomerKycProfile extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_ADDITIONAL_INFORMATION_REQUIRED = 'additional_information_required';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'user_id', 'reference', 'legal_name', 'date_of_birth', 'nationality',
        'residence_country', 'identity_document_type', 'identity_document_number',
        'status', 'submitted_at', 'reviewed_at', 'reviewed_by', 'review_notes',
        'rejection_reason', 'additional_information_request', 'additional_information_response',
        'additional_information_submitted_at', 'verified_at', 'status_before_suspension',
        'suspended_at', 'suspended_by', 'suspension_reason', 'revoked_at', 'revoked_by', 'revocation_reason',
    ];

    protected function casts(): array
    {
        return [
            'legal_name' => 'encrypted',
            'date_of_birth' => 'encrypted',
            'identity_document_number' => 'encrypted',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'additional_information_submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'suspended_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $profile): void {
            $profile->reference ??= (string) Str::uuid();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'uuid');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CustomerKycDocument::class, 'kyc_profile_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CustomerKycReview::class, 'kyc_profile_id');
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED && $this->verified_at !== null;
    }
}
