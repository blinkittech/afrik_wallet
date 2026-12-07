<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BitcoinScanState extends Model
{
    protected $fillable = [
        'network',
        'last_block_hash',
        'last_block_height',
        'last_scanned_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'last_block_height' => 'integer',
            'last_scanned_at' => 'datetime',
        ];
    }
}
