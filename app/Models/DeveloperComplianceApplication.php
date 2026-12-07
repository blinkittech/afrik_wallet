<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DeveloperComplianceApplication extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_ADDITIONAL_INFORMATION_REQUIRED = 'additional_information_required';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const APPLICANT_INDIVIDUAL = 'individual';

    public const APPLICANT_BUSINESS = 'business';

    protected $fillable = [
        'developer_account_id',
        'reference',
        'applicant_type',
        'business_name',
        'business_type',
        'business_registration_status',
        'business_registration_number',
        'registration_country',
        'operating_country',
        'website',
        'contact_phone',
        'business_description',
        'intended_use_case',
        'expected_monthly_volume',
        'operating_countries',
        'target_customer_types',
        'requested_services',
        'compliance_answers',
        'status',
        'submitted_at',
        'reviewed_at',
        'reviewed_by',
        'review_notes',
        'rejection_reason',
        'additional_information_request',
        'additional_information_response',
        'additional_information_response',
        'additional_information_requested_at',
        'additional_information_submitted_at',
        'terms_accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'operating_countries' => 'array',
            'target_customer_types' => 'array',
            'requested_services' => 'array',
            'compliance_answers' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'additional_information_requested_at' => 'datetime',
            'additional_information_submitted_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $application): void {
            if (empty($application->reference)) {
                $application->reference = (string) Str::uuid();
            }
        });
    }

    public function developerAccount(): BelongsTo
    {
        return $this->belongsTo(DeveloperAccount::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceDocument::class,
            'application_id'
        );
    }

    public function isPending(): bool
    {
        return in_array($this->status, [
            self::STATUS_SUBMITTED,
            self::STATUS_UNDER_REVIEW,
            self::STATUS_ADDITIONAL_INFORMATION_REQUIRED,
        ], true);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }
}
