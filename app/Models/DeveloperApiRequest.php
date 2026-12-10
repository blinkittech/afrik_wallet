<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeveloperApiRequest extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'api_key_id',
        'request_id',
        'method',
        'route',
        'status_code',
        'duration_ms',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(DeveloperApiKey::class, 'api_key_id');
    }
}
