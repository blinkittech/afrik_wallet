<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeveloperWebhook extends Model
{
    public const NETWORK_TEST = 'test';
    public const NETWORK_LIVE = 'main';

    protected $fillable = [
        'developer_account_id',
        'developer_app_id',
        'name',
        'url',
        'network',
        'signing_secret',
        'events',
        'is_active',
        'signing_secret_rotated_at',
        'last_delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'signing_secret' => 'encrypted',
            'events' => 'array',
            'is_active' => 'boolean',
            'signing_secret_rotated_at' => 'datetime',
            'last_delivered_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(DeveloperApp::class, 'developer_app_id');
    }

    public function developerAccount(): BelongsTo
    {
        return $this->belongsTo(DeveloperAccount::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(DeveloperWebhookDelivery::class, 'webhook_id');
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }

    public function subscribesTo(string $event): bool
    {
        return $this->is_active
            && in_array($event, $this->events ?? [], true);
    }

    public function isTest(): bool
    {
        return $this->network === self::NETWORK_TEST;
    }

    public function isLive(): bool
    {
        return $this->network === self::NETWORK_LIVE;
    }
}
