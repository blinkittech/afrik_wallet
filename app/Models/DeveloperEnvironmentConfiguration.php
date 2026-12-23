<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeveloperEnvironmentConfiguration extends Model
{
    protected $fillable = ['environment', 'enabled', 'changed_by', 'change_reason'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by', 'uuid');
    }
}
