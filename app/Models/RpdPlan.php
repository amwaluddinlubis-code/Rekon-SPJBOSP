<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu baris Rencana Belanja pada dokumen RPD Pengajuan: rincian
 * belanja diisi manual (satu pembelian dapat menggabungkan
 * beberapa item anggaran), penerima + cara bayar di tingkat
 * baris ini, dan jumlahnya adalah kalkulasi item anggaran
 * terpilih di baliknya (rpd_items).
 */
class RpdPlan extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'rpd_document_id',
        'description',
        'category_key',
        'payment_type',
        'recipient_account_number',
        'recipient_account_name',
        'amount',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'sort_order' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(RpdDocument::class, 'rpd_document_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RpdItem::class, 'rpd_plan_id');
    }

    public function isCash(): bool
    {
        return $this->payment_type === 'tunai';
    }
}
