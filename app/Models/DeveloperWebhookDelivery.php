<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DeveloperWebhookDelivery extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'webhook_id',
        'event_id',
        'event_type',
        'network',
        'webhook_url',
        'payload',
        'source_event_key',
        'status',
        'attempts',
        'max_attempts',
        'last_http_status',
        'last_response_body',
        'last_error',
        'last_attempt_at',
        'next_attempt_at',
        'queued_at',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'last_http_status' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'queued_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $delivery): void {
            if (empty($delivery->event_id)) {
                $delivery->event_id = (string) Str::uuid();
            }
        });
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(DeveloperWebhook::class, 'webhook_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function canRetry(): bool
    {
        return $this->status === self::STATUS_PENDING
            && $this->attempts < $this->max_attempts;
    }
}