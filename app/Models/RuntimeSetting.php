<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RuntimeSetting extends Model
{
    protected $fillable = ['key', 'value', 'changed_by', 'change_reason'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by', 'uuid');
    }
}
