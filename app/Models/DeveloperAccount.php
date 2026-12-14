<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DeveloperAccount extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const LIVE_NOT_REQUESTED = 'not_requested';

    public const LIVE_PENDING = 'pending';

    public const LIVE_UNDER_REVIEW = 'under_review';

    public const LIVE_ADDITIONAL_INFORMATION_REQUIRED = 'additional_information_required';

    public const LIVE_APPROVED = 'approved';

    public const LIVE_REJECTED = 'rejected';

    protected $fillable = [
        'user_id',
        'status',
        'activated_at',
        'live_access_status',
        'live_requested_at',
        'live_reviewed_at',
        'live_reviewed_by',
        'live_rejection_reason',
        'suspended_at',
        'suspended_by',
        'suspension_reason',
    ];

    protected function casts(): array
    {
        return [
            'activated_at' => 'datetime',
            'live_requested_at' => 'datetime',
            'live_reviewed_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function liveReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'live_reviewed_by', 'uuid');
    }

    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by', 'uuid');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(
            DeveloperComplianceApplication::class,
            'developer_account_id'
        );
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(
            DeveloperApiKey::class,
            'user_id',
            'user_id'
        );
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function hasApprovedLiveAccess(): bool
    {
        return $this->live_access_status === self::LIVE_APPROVED;
    }

    public function canUseLiveApi(): bool
    {
        return $this->isActive() && $this->hasApprovedLiveAccess();
    }

    public function latestApplication(): HasOne
    {
        return $this->applications()->one()->latestOfMany();
    }


    public function apps(): HasMany
    {
        return $this->hasMany(DeveloperApp::class, 'developer_account_id');
    }

    public function webhooks(): HasMany
    {
        return $this->hasMany(DeveloperWebhook::class);
    }

}
