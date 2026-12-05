<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris rencana RKAS: snapshot hierarki Program/Sub Program/
 * Kegiatan + rekening saat item dibuat, dengan volume per bulan
 * (vol_b01..vol_b12) dalam satu baris. Jumlah selalu turunan
 * volume × harga satuan (tidak disimpan).
 */
class RkasPlanItem extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'rkas_plan_id',
        'program_code',
        'program_name',
        'sub_program_code',
        'sub_program_name',
        'activity_code',
        'activity_name',
        'account_code',
        'account_name',
        'description',
        'unit',
        'unit_price',
        'vol_b01',
        'vol_b02',
        'vol_b03',
        'vol_b04',
        'vol_b05',
        'vol_b06',
        'vol_b07',
        'vol_b08',
        'vol_b09',
        'vol_b10',
        'vol_b11',
        'vol_b12',
        'source',
        'source_rapbs_id',
        'source_unit_price',
        'absorption_percent',
        'priority_flag',
        'juknis_component',
        'sort_order',
    ];

    protected function casts(): array
    {
        $casts = [
            'unit_price' => 'float',
            'source_unit_price' => 'float',
            'absorption_percent' => 'float',
            'priority_flag' => 'boolean',
            'sort_order' => 'integer',
        ];
        for ($month = 1; $month <= 12; $month++) {
            $casts[sprintf('vol_b%02d', $month)] = 'float';
        }

        return $casts;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RkasPlan::class, 'rkas_plan_id');
    }

    /** Volume satu bulan (1–12). */
    public function monthVolume(int $month): float
    {
        return (float) $this->{sprintf('vol_b%02d', $month)};
    }

    /** Jumlah satu bulan (1–12) = volume × harga satuan. */
    public function monthAmount(int $month): float
    {
        return $this->monthVolume($month) * (float) $this->unit_price;
    }

    /** Akumulasi jumlah satu triwulan (1–4) = jumlah 3 bulannya. */
    public function quarterAmount(int $quarter): float
    {
        $total = 0.0;
        for ($offset = 0; $offset < 3; $offset++) {
            $total += $this->monthAmount(($quarter - 1) * 3 + $offset + 1);
        }

        return $total;
    }

    public function totalAmount(): float
    {
        $total = 0.0;
        for ($month = 1; $month <= 12; $month++) {
            $total += $this->monthAmount($month);
        }

        return $total;
    }

    /**
     * Penanda visual serapan 0% tahun basis (snapshot saat
     * rekomendasi disalin). Null berarti data serapan tidak
     * tersedia — item seperti itu tidak diberi penanda.
     */
    public function isZeroAbsorption(): bool
    {
        return $this->absorption_percent !== null && abs((float) $this->absorption_percent) < 0.005;
    }
}
