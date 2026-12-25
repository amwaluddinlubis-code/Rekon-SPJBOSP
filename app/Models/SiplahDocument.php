<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiplahDocument extends Model
{
    protected $fillable = [
        'order_id',
        'slug',
        'status',
        'file_path',
        'mime_type',
        'file_size',
        'fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'fetched_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SiplahOrder::class, 'order_id');
    }
}
