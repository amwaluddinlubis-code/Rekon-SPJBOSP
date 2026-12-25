<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiplahOrder extends Model
{
    protected $fillable = [
        'school_id',
        'user_id',
        'siplah_order_id',
        'order_no',
        'order_date',
        'status_key',
        'status_label',
        'merchant_name',
        'merchant_address',
        'merchant_npwp',
        'marketplace_name',
        'total_price',
        'tax_price',
        'shipping_cost',
        'summary',
        'detail',
        'detail_synced_at',
        'last_synced_at',
        'linked_transaction_id',
        'linked_at',
        'linked_by',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'total_price' => 'decimal:2',
            'tax_price' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'summary' => 'array',
            'detail' => 'array',
            'detail_synced_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'linked_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function linker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SiplahDocument::class, 'order_id');
    }
}
