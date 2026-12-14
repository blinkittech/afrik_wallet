<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeveloperLightningApiRequest extends Model
{
    public const STATUS_INITIATING = 'initiating';
    public const STATUS_READY = 'ready';
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'developer_account_id', 'developer_app_id', 'network', 'user_id', 'api_key_id', 'operation',
        'idempotency_hash', 'request_hash', 'reference', 'status',
        'lightning_payment_id', 'failure_code', 'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function developerAccount(): BelongsTo
    {
        return $this->belongsTo(DeveloperAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(DeveloperApiKey::class, 'api_key_id');
    }

    public function lightningPayment(): BelongsTo
    {
        return $this->belongsTo(LightningPayment::class);
    }
}
