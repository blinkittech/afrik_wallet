<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayoutProviderEnvironment extends Model
{
    protected $fillable = ['provider_identifier', 'environment', 'enabled', 'active', 'base_url', 'settings', 'changed_by', 'change_reason'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'active' => 'boolean', 'settings' => 'encrypted:array'];
    }
}
