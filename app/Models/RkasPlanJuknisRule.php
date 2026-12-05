<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Aturan pemetaan kode rekening → komponen juknis untuk
 * validasi Perencanaan RKAS. Satu baris = satu pola (awalan
 * atau kode persis) untuk satu komponen, beserta batas persen
 * dan arahnya (maks/min). Urutan periksa mengikuti sort_order.
 * Baris dapat diedit tanpa mengubah kode; nilai bawaan diisi
 * migrasi 2026_12_05_000003.
 */
class RkasPlanJuknisRule extends Model
{
    public const MATCH_PREFIX = 'prefix';

    public const MATCH_EXACT = 'exact';

    public const DIRECTION_MAX = 'max';

    public const DIRECTION_MIN = 'min';

    protected $connection = 'school';

    protected $fillable = [
        'component',
        'label',
        'match_type',
        'pattern',
        'limit_percent',
        'direction',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'limit_percent' => 'float',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
