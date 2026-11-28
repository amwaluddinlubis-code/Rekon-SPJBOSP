<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alokasi item anggaran di balik satu baris Rencana Belanja
 * (RpdPlan): snapshot rencana/realisasi/volume/harga satuan
 * RKAS saat dipilih, dan requested_amount adalah total alokasi
 * baris ini (volume × harga satuan, atau jumlah langsung bila
 * harga satuan tidak tersedia di RKAS).
 */
class RpdItem extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'rpd_document_id',
        'rpd_plan_id',
        'source_rapbs_id',
        'account_code',
        'account_name',
        'description',
        'category_key',
        'plan_amount',
        'realized_amount',
        'volume',
        'unit',
        'unit_price',
        'requested_amount',
        'payment_type',
        'recipient_account_number',
        'recipient_account_name',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'plan_amount' => 'float',
            'realized_amount' => 'float',
            'volume' => 'float',
            'unit_price' => 'float',
            'requested_amount' => 'float',
            'sort_order' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(RpdDocument::class, 'rpd_document_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RpdPlan::class, 'rpd_plan_id');
    }

    public function isCash(): bool
    {
        return $this->payment_type === 'tunai';
    }
}
