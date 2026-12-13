<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerKycReview extends Model
{
    protected $fillable = ['kyc_profile_id', 'reviewed_by', 'action', 'notes', 'metadata'];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CustomerKycProfile::class, 'kyc_profile_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'uuid');
    }
}
