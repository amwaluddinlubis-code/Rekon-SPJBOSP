<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Kepala dokumen RPD Pengajuan Pencairan (format dinas) pada
 * database sekolah aktif. Konteks dokumen adalah tahun anggaran
 * + sumber dana aktif saat dibuat; tiga bulan cakupan diturunkan
 * dari start_month (tiga bulan berurutan).
 */
class RpdDocument extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'fiscal_year_id',
        'fund_source_id',
        'quarter_label',
        'start_month',
        'need_month_1',
        'need_month_2',
        'need_month_3',
        'sign_place',
        'sign_date',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_month' => 'integer',
            'need_month_1' => 'float',
            'need_month_2' => 'float',
            'need_month_3' => 'float',
            'sign_date' => 'date',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(RpdItem::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(RpdPlan::class);
    }

    /** @return list<int> Tiga bulan cakupan dokumen (1–12). */
    public function months(): array
    {
        return [$this->start_month, $this->start_month + 1, $this->start_month + 2];
    }

    /** @return list<float> Kebutuhan RKAS beku per bulan cakupan. */
    public function monthNeeds(): array
    {
        return [(float) $this->need_month_1, (float) $this->need_month_2, (float) $this->need_month_3];
    }

    public function totalRequested(): float
    {
        return (float) $this->plans->sum('amount');
    }
}
