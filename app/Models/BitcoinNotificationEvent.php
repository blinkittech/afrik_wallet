<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BitcoinNotificationEvent extends Model
{
    protected $fillable = [
        'event_key',
        'event_type',
        'user_id',
        'subject_type',
        'subject_id',
        'payload',
        'status',
        'attempts',
        'available_at',
        'locked_until',
        'sent_at',
        'last_error'
    ];

    protected function casts(): array
    {
        return [
            'payload'=>'array',
            'attempts'=>'integer',
            'available_at'=>'datetime',
            'locked_until'=>'datetime',
            'sent_at'=>'datetime'
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'uuid');
    }
}
