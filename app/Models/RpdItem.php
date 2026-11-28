<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item terpilih pada dokumen RPD Pengajuan: satu baris anggaran
 * RKAS (rapbs) dengan jumlah penarikan custom. plan_amount dan
 * realized_amount adalah snapshot saat item ditambahkan;
 * requested_amount tidak boleh melebihi sisa yang tersedia
 * (rencana − realisasi BKU − klaim dokumen lain).
 */
class RpdItem extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'rpd_document_id',
        'source_rapbs_id',
        'account_code',
        'account_name',
        'description',
        'category_key',
        'plan_amount',
        'realized_amount',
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
            'requested_amount' => 'float',
            'sort_order' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(RpdDocument::class, 'rpd_document_id');
    }

    public function isCash(): bool
    {
        return $this->payment_type === 'tunai';
    }
}
