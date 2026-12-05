<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Kepala rencana RKAS tahun berikutnya pada database sekolah
 * aktif. Konteks rencana adalah tahun target + sumber dana;
 * pagu wajib habis dibagi 4 sehingga target akumulasi tiap
 * triwulan tepat pagu/4 (ketentuan dinas). Status draft dapat
 * diedit; status final terkunci sampai dibuka kembali.
 */
class RkasPlan extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_FINAL = 'final';

    protected $connection = 'school';

    protected $fillable = [
        'fiscal_year_id',
        'fund_source_id',
        'base_fiscal_year_id',
        'base_revision_id',
        'pagu',
        'price_increase_percent',
        'status',
        'title',
        'notes',
        'created_by',
        'updated_by',
        'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'pagu' => 'float',
            'price_increase_percent' => 'float',
            'finalized_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(RkasPlanItem::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function baseFiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'base_fiscal_year_id');
    }

    public function fundSource(): BelongsTo
    {
        return $this->belongsTo(FundSource::class, 'fund_source_id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isFinal(): bool
    {
        return $this->status === self::STATUS_FINAL;
    }

    /** Target akumulasi satu triwulan (pagu selalu kelipatan 4). */
    public function quarterTarget(): float
    {
        return (float) $this->pagu / 4;
    }

    /**
     * Akumulasi jumlah rencana per triwulan dari item yang dimuat.
     *
     * @return array<int, float> Kunci 1..4 (triwulan I..IV).
     */
    public function quarterTotals(): array
    {
        $totals = [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.0];
        foreach ($this->items as $item) {
            for ($quarter = 1; $quarter <= 4; $quarter++) {
                $totals[$quarter] += $item->quarterAmount($quarter);
            }
        }

        return $totals;
    }

    /** Selisih akumulasi triwulan dari target; 0 berarti tepat sama. */
    public function quarterDifferences(): array
    {
        $target = $this->quarterTarget();

        return array_map(
            fn (float $total): float => round($total - $target, 2),
            $this->quarterTotals(),
        );
    }

    public function quartersBalanced(): bool
    {
        foreach ($this->quarterDifferences() as $difference) {
            if (abs($difference) > 0.005) {
                return false;
            }
        }

        return true;
    }
}
