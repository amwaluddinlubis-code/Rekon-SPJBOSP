<?php

namespace App\Services;

use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alat penyeimbang distribusi sama rata (Tahap 3): ringkasan
 * akumulasi per triwulan vs target Pagu/4, saran pindah item
 * utuh, dan saran pecah item. Semua saran hanya pratinjau —
 * perubahan diterapkan lewat applyMove()/applySplit() sesudah
 * dikonfirmasi operator, tercatat audit, dan hanya pada
 * rencana draft. Total jumlah item tidak berubah oleh
 * pindah/pecah (volume hanya berpindah antar bulan).
 */
class RkasPlanBalancerService
{
    public function __construct(private readonly OperationalAuditService $audit) {}

    /**
     * Ringkasan akumulasi per triwulan vs target.
     *
     * @return array{target:float, pagu:float, total:float, quarters:array<int, array{total:float, target:float, difference:float, status:string}>}
     */
    public function quarterSummary(RkasPlan $plan): array
    {
        $plan->loadMissing('items');
        $target = $plan->quarterTarget();
        $totals = $plan->quarterTotals();

        $quarters = [];
        foreach ($totals as $quarter => $total) {
            $difference = round($total - $target, 2);
            $quarters[$quarter] = [
                'total' => $total,
                'target' => $target,
                'difference' => $difference,
                'status' => abs($difference) <= 0.005 ? 'pas' : ($difference > 0 ? 'kelebihan' : 'kekurangan'),
            ];
        }

        return [
            'target' => $target,
            'pagu' => (float) $plan->pagu,
            'total' => array_sum($totals),
            'quarters' => $quarters,
        ];
    }

    /**
     * Pasangan triwulan bawaan untuk penyeimbangan: triwulan
     * kelebihan terbesar → triwulan kekurangan terbesar.
     * Null bila semua triwulan sudah pas.
     *
     * @return array{from:int, to:int}|null
     */
    public function defaultBalancePair(RkasPlan $plan): ?array
    {
        $summary = $this->quarterSummary($plan);
        $from = null;
        $to = null;
        foreach ($summary['quarters'] as $quarter => $row) {
            if ($row['difference'] > 0.005 && ($from === null || $row['difference'] > $summary['quarters'][$from]['difference'])) {
                $from = $quarter;
            }
            if ($row['difference'] < -0.005 && ($to === null || $row['difference'] < $summary['quarters'][$to]['difference'])) {
                $to = $quarter;
            }
        }

        return $from !== null && $to !== null ? ['from' => $from, 'to' => $to] : null;
    }

    /**
     * Item terbesar pada satu triwulan (kandidat dipindah/
     * dipecah), urut dari jumlah triwulan terbesar.
     *
     * @return Collection<int, RkasPlanItem>
     */
    public function largestItemsInQuarter(RkasPlan $plan, int $quarter, int $limit = 5): Collection
    {
        $plan->loadMissing('items');

        return $plan->items
            ->filter(fn (RkasPlanItem $item): bool => $item->quarterAmount($quarter) > 0)
            ->sortByDesc(fn (RkasPlanItem $item): float => $item->quarterAmount($quarter))
            ->take($limit)
            ->values();
    }

    /**
     * Saran pindah item utuh: item pada triwulan sumber yang
     * jumlahnya paling dekat (≤ kelebihan sumber dan ≤
     * kekurangan tujuan). Null bila tidak ada item yang pas.
     *
     * @return array{item_id:int, description:string, from:int, to:int, amount:float, quarters_after:array<int, float>}|null
     */
    public function suggestMove(RkasPlan $plan, int $from, int $to): ?array
    {
        if ($from === $to) {
            return null;
        }
        $summary = $this->quarterSummary($plan);
        $excess = $summary['quarters'][$from]['difference'];
        $deficit = -$summary['quarters'][$to]['difference'];
        if ($excess <= 0.005 || $deficit <= 0.005) {
            return null;
        }

        $limit = min($excess, $deficit);
        $plan->loadMissing('items');
        $candidate = $plan->items
            ->filter(fn (RkasPlanItem $item): bool => $item->quarterAmount($from) > 0 && $item->quarterAmount($from) <= $limit + 0.005)
            ->sortByDesc(fn (RkasPlanItem $item): float => $item->quarterAmount($from))
            ->first();
        if ($candidate === null) {
            return null;
        }

        $amount = $candidate->quarterAmount($from);
        $quartersAfter = $plan->quarterTotals();
        $quartersAfter[$from] -= $amount;
        $quartersAfter[$to] += $amount;

        return [
            'item_id' => $candidate->id,
            'description' => $candidate->description,
            'from' => $from,
            'to' => $to,
            'amount' => $amount,
            'quarters_after' => $quartersAfter,
        ];
    }

    /**
     * Terapkan pindah item utuh antar triwulan: volume 3 bulan
     * triwulan sumber bergeser ke bulan berindeks sama pada
     * triwulan tujuan. Total item tidak berubah.
     *
     * @throws ValidationException
     */
    public function applyMove(RkasPlan $plan, int $itemId, int $from, int $to, int $actorId): RkasPlanItem
    {
        $this->assertDraft($plan, 'dipindah itemnya');
        if ($from === $to) {
            throw ValidationException::withMessages(['plan' => 'Triwulan sumber dan tujuan tidak boleh sama.']);
        }

        $item = $plan->items()->findOrFail($itemId);
        $amount = $item->quarterAmount($from);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['plan' => 'Item tidak memiliki volume pada triwulan sumber.']);
        }

        DB::connection('school')->transaction(function () use ($item, $from, $to): void {
            for ($offset = 0; $offset < 3; $offset++) {
                $sourceMonth = ($from - 1) * 3 + $offset + 1;
                $targetMonth = ($to - 1) * 3 + $offset + 1;
                $volume = $item->monthVolume($sourceMonth);
                $item->{sprintf('vol_b%02d', $targetMonth)} = round($item->monthVolume($targetMonth) + $volume, 2);
                $item->{sprintf('vol_b%02d', $sourceMonth)} = 0.0;
            }
            $item->save();
        });

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_move',
            'Memindah item "'.$item->description.'" (Rp '.number_format($amount, 0, ',', '.').
            ') dari triwulan '.$from.' ke triwulan '.$to.' pada rencana RKAS.',
        );

        return $item->fresh();
    }

    /**
     * Saran pecah item: volume sebesar kebutuhan penyeimbang
     * (min kelebihan sumber, kekurangan tujuan) dibagi harga
     * satuan, dibulatkan 2 desimal, dari item terbesar pada
     * triwulan sumber. Null bila tidak ada kandidat.
     *
     * @return array{item_id:int, description:string, from:int, to:int, volume:float, unit:string, unit_price:float, amount:float, quarters_after:array<int, float>}|null
     */
    public function suggestSplit(RkasPlan $plan, int $from, int $to): ?array
    {
        if ($from === $to) {
            return null;
        }
        $summary = $this->quarterSummary($plan);
        $excess = $summary['quarters'][$from]['difference'];
        $deficit = -$summary['quarters'][$to]['difference'];
        if ($excess <= 0.005 || $deficit <= 0.005) {
            return null;
        }

        $candidate = $this->largestItemsInQuarter($plan, $from, 1)->first();
        if ($candidate === null || (float) $candidate->unit_price <= 0) {
            return null;
        }

        $needed = min($excess, $deficit);
        $sourceVolume = 0.0;
        for ($offset = 0; $offset < 3; $offset++) {
            $sourceVolume += $candidate->monthVolume(($from - 1) * 3 + $offset + 1);
        }
        $volume = round($needed / (float) $candidate->unit_price, 2);
        $volume = min($volume, round($sourceVolume, 2));
        if ($volume <= 0) {
            return null;
        }

        $amount = $volume * (float) $candidate->unit_price;
        $quartersAfter = $plan->quarterTotals();
        $quartersAfter[$from] -= $amount;
        $quartersAfter[$to] += $amount;

        return [
            'item_id' => $candidate->id,
            'description' => $candidate->description,
            'from' => $from,
            'to' => $to,
            'volume' => $volume,
            'unit' => (string) $candidate->unit,
            'unit_price' => (float) $candidate->unit_price,
            'amount' => $amount,
            'quarters_after' => $quartersAfter,
        ];
    }

    /**
     * Terapkan pecah item: volume hasil hitung ulang saran
     * dipindah dari bulan-bulan triwulan sumber (bulan terakhir
     * lebih dulu) ke bulan berindeks sama pada triwulan tujuan.
     * Total item tidak berubah.
     *
     * @throws ValidationException
     */
    public function applySplit(RkasPlan $plan, int $itemId, int $from, int $to, int $actorId): RkasPlanItem
    {
        $this->assertDraft($plan, 'dipecah itemnya');
        if ($from === $to) {
            throw ValidationException::withMessages(['plan' => 'Triwulan sumber dan tujuan tidak boleh sama.']);
        }

        $suggestion = $this->suggestSplit($plan, $from, $to);
        if ($suggestion === null || $suggestion['item_id'] !== $itemId) {
            throw ValidationException::withMessages(['plan' => 'Saran pecah tidak lagi berlaku; muat ulang pratinjau penyeimbang.']);
        }

        $item = $plan->items()->findOrFail($itemId);
        $remaining = $suggestion['volume'];

        DB::connection('school')->transaction(function () use ($item, $from, $to, &$remaining): void {
            for ($offset = 2; $offset >= 0 && $remaining > 0; $offset--) {
                $sourceMonth = ($from - 1) * 3 + $offset + 1;
                $targetMonth = ($to - 1) * 3 + $offset + 1;
                $take = min($item->monthVolume($sourceMonth), $remaining);
                if ($take <= 0) {
                    continue;
                }
                $item->{sprintf('vol_b%02d', $sourceMonth)} = round($item->monthVolume($sourceMonth) - $take, 2);
                $item->{sprintf('vol_b%02d', $targetMonth)} = round($item->monthVolume($targetMonth) + $take, 2);
                $remaining = round($remaining - $take, 2);
            }
            $item->save();
        });

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_split',
            'Memecah item "'.$item->description.'" (volume '.number_format($suggestion['volume'], 2, ',', '.').
            ' '.$suggestion['unit'].', Rp '.number_format($suggestion['amount'], 0, ',', '.').
            ') dari triwulan '.$from.' ke triwulan '.$to.' pada rencana RKAS.',
        );

        return $item->fresh();
    }

    /** @throws ValidationException */
    private function assertDraft(RkasPlan $plan, string $verb): void
    {
        if (! $plan->isDraft()) {
            throw ValidationException::withMessages([
                'plan' => 'Rencana berstatus final terkunci dan tidak dapat '.$verb.'; buka kembali terlebih dahulu.',
            ]);
        }
    }
}
