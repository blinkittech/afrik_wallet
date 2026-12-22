<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeveloperApiKey extends Model
{
    protected $fillable = [
        'user_id',
        'developer_app_id',
        'name',
        'key_prefix',
        'publishable_key',
        'secret_hash',
        'network',
        'lightning_network',
        'scopes',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected $hidden = [
        'secret_hash',
    ];

    public function allowsScope(string $scope): bool
    {
        return is_array($this->scopes)
            && in_array($scope, $this->scopes, true);
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(DeveloperApp::class, 'developer_app_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(DeveloperApiRequest::class, 'api_key_id');
    }


    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && ($this->developer_app_id === null || ($this->app && $this->app->isUsable()))
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && in_array($this->network, ['testnet4', 'main'], true);
    }

    public function getMaskedPrefixAttribute(): string
    {
        return $this->key_prefix . '.••••••••';
    }
}
