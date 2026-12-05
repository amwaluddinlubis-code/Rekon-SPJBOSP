<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Penyalin rekomendasi RKAS dari data tahun sebelumnya ke draf
 * rencana (Tahap 2 Perencanaan RKAS). Prioritas sumber mengikuti
 * pola RkasPlanningSuggestionService::build(): tabel normalisasi
 * `arkas_rkas_items` adalah sumber utama; snapshot mirror
 * tersaring revisi (ArkasMirrorBudgetService::snapshot) hanya
 * fallback bila normalisasi kosong untuk sumber dana terkait.
 * Mirror mentah tidak pernah dijumlahkan tanpa filter revisi.
 *
 * Tahun basis adalah tahun terakhir sebelum tahun target pada
 * sumber dana yang sama yang benar-benar memiliki data anggaran.
 * Penyalinan menolak berjalan bila tidak ada data sama sekali.
 * Penempatan awal per bulan mengikuti distribusi bulanan tahun
 * lalu (rapbs_periode); bila rincian bulanan tidak tersedia,
 * volume triwulan dibagi rata ke 3 bulannya. Persen serapan
 * tahun basis disimpan sebagai snapshot (absorption_percent);
 * null bila data serapan tidak tersedia.
 */
class RkasPlanRecommendationService
{
    public const SOURCE_NORMALIZED = 'normalized';

    public const SOURCE_MIRROR = 'mirror';

    public function __construct(
        private readonly OperationalAuditService $audit,
        private readonly ArkasMirrorBudgetService $mirrorBudget,
        private readonly ArkasActivityHierarchyResolver $hierarchy,
        private readonly RkasPlanJuknisMapper $juknis,
    ) {}

    /**
     * Salin seluruh item tahun basis menjadi baris rencana.
     * Item lama bersumber tahun_lalu diganti; item manual tidak
     * disentuh. Harga rencana = harga tahun lalu × (1 + faktor
     * kenaikan rencana), dibulatkan ke rupiah penuh.
     *
     * @return array{source:string, base_year:int, base_fiscal_year_id:int, items:int, total:float, zero_absorption:int}
     *
     * @throws ValidationException
     */
    public function copyFromBaseYear(RkasPlan $plan, int $actorId): array
    {
        $this->assertDraft($plan, 'disalin rekomendasinya');

        $base = $this->resolveBaseYear($plan);
        $rows = $base['source'] === self::SOURCE_NORMALIZED
            ? $this->normalizedRows($base['year'], (int) $plan->fund_source_id)
            : $this->mirrorRows($base['year'], (int) $plan->fund_source_id);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'plan' => 'Data anggaran tahun '.$base['year']->year.' kosong; rekomendasi tidak dapat disalin.',
            ]);
        }

        $percent = (float) $plan->price_increase_percent;
        $total = 0.0;
        $zeroAbsorption = 0;

        DB::connection('school')->transaction(function () use ($plan, $base, $rows, $percent, $actorId, &$total, &$zeroAbsorption): void {
            $plan->items()->where('source', 'tahun_lalu')->delete();

            $sortOrder = (int) $plan->items()->max('sort_order');
            foreach ($rows as $row) {
                $unitPrice = $this->increasedPrice($row['source_unit_price'], $percent);
                $item = $plan->items()->create([
                    'program_code' => $row['program_code'],
                    'program_name' => $row['program_name'],
                    'sub_program_code' => $row['sub_program_code'],
                    'sub_program_name' => $row['sub_program_name'],
                    'activity_code' => $row['activity_code'],
                    'activity_name' => $row['activity_name'],
                    'account_code' => $row['account_code'],
                    'account_name' => $row['account_name'],
                    'description' => $row['description'],
                    'unit' => $row['unit'],
                    'unit_price' => $unitPrice,
                    ...$row['volumes'],
                    'source' => 'tahun_lalu',
                    'source_rapbs_id' => $row['source_rapbs_id'],
                    'source_unit_price' => $row['source_unit_price'],
                    'absorption_percent' => $row['absorption_percent'],
                    'juknis_component' => $this->juknis->componentFor($row['account_code']),
                    'sort_order' => ++$sortOrder,
                ]);
                $total += $item->totalAmount();
                if ($item->isZeroAbsorption()) {
                    $zeroAbsorption++;
                }
            }

            $plan->fill([
                'base_fiscal_year_id' => $base['year']->id,
                'base_revision_id' => $base['revision_id'],
                'updated_by' => $actorId,
            ])->save();
        });

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'copy_recommendation',
            'Menyalin '.count($rows).' item rekomendasi dari tahun '.$base['year']->year.
            ' (sumber '.($base['source'] === self::SOURCE_NORMALIZED ? 'normalisasi' : 'snapshot mirror').
            ', total Rp '.number_format($total, 0, ',', '.').', '.$zeroAbsorption.' item serapan 0%).',
        );

        return [
            'source' => $base['source'],
            'base_year' => (int) $base['year']->year,
            'base_fiscal_year_id' => (int) $base['year']->id,
            'items' => count($rows),
            'total' => $total,
            'zero_absorption' => $zeroAbsorption,
        ];
    }

    /**
     * Pratinjau penerapan faktor kenaikan: total item tahun_lalu
     * sebelum dan sesudah, tanpa mengubah data.
     *
     * @return array{before:float, after:float, items:int}
     */
    public function previewPriceIncrease(RkasPlan $plan, float $percent): array
    {
        $before = 0.0;
        $after = 0.0;
        $count = 0;
        foreach ($this->increasableItems($plan) as $item) {
            $volume = 0.0;
            for ($month = 1; $month <= 12; $month++) {
                $volume += $item->monthVolume($month);
            }
            $before += $volume * (float) $item->unit_price;
            $after += $volume * $this->increasedPrice((float) $item->source_unit_price, $percent);
            $count++;
        }

        return ['before' => $before, 'after' => $after, 'items' => $count];
    }

    /**
     * Terapkan faktor kenaikan ke semua item tahun_lalu (dihitung
     * ulang dari harga tahun lalu) dan simpan persennya pada
     * rencana. Item manual tidak berubah.
     *
     * @return array{before:float, after:float, items:int}
     *
     * @throws ValidationException
     */
    public function applyPriceIncrease(RkasPlan $plan, float $percent, int $actorId): array
    {
        $this->assertDraft($plan, 'diubah harganya');
        $preview = $this->previewPriceIncrease($plan, $percent);

        DB::connection('school')->transaction(function () use ($plan, $percent, $actorId): void {
            foreach ($this->increasableItems($plan) as $item) {
                $item->fill(['unit_price' => $this->increasedPrice((float) $item->source_unit_price, $percent)])->save();
            }
            $plan->fill([
                'price_increase_percent' => $percent,
                'updated_by' => $actorId,
            ])->save();
        });

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'price_increase',
            'Menerapkan faktor kenaikan harga '.rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',').
            '% ke '.$preview['items'].' item tahun lalu (total Rp '.number_format($preview['before'], 0, ',', '.').
            ' menjadi Rp '.number_format($preview['after'], 0, ',', '.').').',
        );

        return $preview;
    }

    /**
     * Tahun basis: tahun terakhir sebelum tahun target pada
     * sumber dana yang sama yang memiliki data anggaran, beserta
     * jalur sumbernya (normalisasi didahulukan).
     *
     * @return array{year:FiscalYear, source:string, revision_id:?string}
     *
     * @throws ValidationException
     */
    private function resolveBaseYear(RkasPlan $plan): array
    {
        $plan->loadMissing('fiscalYear');
        $target = $plan->fiscalYear;
        $fundSourceId = (int) $plan->fund_source_id;
        $candidates = FiscalYear::query()
            ->where('fund_source_id', $fundSourceId)
            ->where('year', '<', (int) $target->year)
            ->orderByDesc('year')
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->hasNormalizedRows((int) $candidate->id, $fundSourceId)) {
                return ['year' => $candidate, 'source' => self::SOURCE_NORMALIZED, 'revision_id' => $this->normalizedRevisionId((int) $candidate->id, $fundSourceId)];
            }
            if ($this->mirrorBudget->snapshot($fundSourceId, (int) $candidate->year)['rows']->isNotEmpty()) {
                return ['year' => $candidate, 'source' => self::SOURCE_MIRROR, 'revision_id' => $this->mirrorBudget->latestRevisionId($fundSourceId, (int) $candidate->year)];
            }
        }

        throw ValidationException::withMessages([
            'plan' => 'Tidak ada data anggaran tahun sebelumnya pada sumber dana ini; rekomendasi tidak dapat disalin.',
        ]);
    }

    private function hasNormalizedRows(int $fiscalYearId, int $fundSourceId): bool
    {
        return Schema::connection('school')->hasTable('arkas_rkas_items')
            && DB::connection('school')->table('arkas_rkas_items')
                ->where('fiscal_year_id', $fiscalYearId)
                ->where('fund_source_id', $fundSourceId)
                ->exists();
    }

    /** Jejak revisi jalur normalisasi dari payload baris pertama. */
    private function normalizedRevisionId(int $fiscalYearId, int $fundSourceId): ?string
    {
        $payload = DB::connection('school')->table('arkas_rkas_items')
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('fund_source_id', $fundSourceId)
            ->value('payload');
        $decoded = json_decode((string) $payload, true);
        $revisionId = is_array($decoded) ? (string) (ArkasMirrorResolver::field($decoded, ['ID_ANGGARAN']) ?? '') : '';

        return $revisionId !== '' ? $revisionId : null;
    }

    /**
     * Baris rekomendasi dari tabel normalisasi tahun basis.
     *
     * @return array<int, array{program_code:string, program_name:string, sub_program_code:string, sub_program_name:string, activity_code:string, activity_name:string, account_code:string, account_name:?string, description:string, unit:string, source_unit_price:float, volumes:array<string,float>, source_rapbs_id:string, absorption_percent:?float}>
     */
    private function normalizedRows(FiscalYear $baseYear, int $fundSourceId): array
    {
        $db = DB::connection('school');
        $records = $db->table('arkas_rkas_items')
            ->where('fiscal_year_id', $baseYear->id)
            ->where('fund_source_id', $fundSourceId)
            ->orderBy('activity_code')
            ->orderBy('id')
            ->get();

        $monthlyVolumes = $this->monthlyVolumesFromPeriods();
        [$realization, $realizationAvailable] = $this->normalizedRealization((int) $baseYear->id, $fundSourceId);
        $hierarchyNames = $this->referenceNames('arkas_mirror_ref_kode', 'ID_KODE', ['URAIAN_KODE', 'NAMA'], (int) $baseYear->year);
        $accountNames = $this->referenceNames('arkas_mirror_ref_rekening', 'KODE_REKENING', ['NAMA_REKENING', 'URAIAN_REKENING', 'NAMA'], (int) $baseYear->year);

        $rows = [];
        foreach ($records as $record) {
            $payload = json_decode((string) $record->payload, true);
            $payload = is_array($payload) ? $payload : [];
            $activityCode = trim((string) $record->activity_code, '.');
            $codes = $this->hierarchy->codesForActivity($activityCode);
            $programCode = trim((string) (ArkasMirrorResolver::field($payload, ['KODE_PROGRAM']) ?: $codes['program_code']), '.');
            $subProgramCode = trim((string) (ArkasMirrorResolver::field($payload, ['KODE_SUB_PROGRAM']) ?: $codes['sub_program_code']), '.');
            $rapbsId = (string) $record->source_rapbs_id;
            $amount = (float) $record->amount;

            $rows[] = [
                'program_code' => $programCode,
                'program_name' => (string) (ArkasMirrorResolver::field($payload, ['NAMA_PROGRAM']) ?: ($hierarchyNames[$programCode] ?? '')),
                'sub_program_code' => $subProgramCode,
                'sub_program_name' => (string) (ArkasMirrorResolver::field($payload, ['NAMA_SUB_PROGRAM']) ?: ($hierarchyNames[$subProgramCode] ?? '')),
                'activity_code' => $activityCode,
                'activity_name' => (string) ($record->activity_name ?: 'Kegiatan belum diisi'),
                'account_code' => (string) $record->account_code,
                'account_name' => $accountNames[(string) $record->account_code] ?? null,
                'description' => (string) ($record->description ?: 'Tanpa uraian'),
                'unit' => (string) (ArkasMirrorResolver::field($payload, ['SATUAN']) ?? ''),
                'source_unit_price' => (float) (ArkasMirrorResolver::field($payload, ['HARGA_SATUAN']) ?? 0),
                'volumes' => $monthlyVolumes[$rapbsId] ?? $this->quarterVolumesToMonths($payload),
                'source_rapbs_id' => $rapbsId,
                'absorption_percent' => $this->absorptionPercent($realization[$rapbsId] ?? 0.0, $amount, $realizationAvailable),
            ];
        }

        return $rows;
    }

    /**
     * Baris rekomendasi dari snapshot mirror tersaring revisi.
     *
     * @return array<int, array{program_code:string, program_name:string, sub_program_code:string, sub_program_name:string, activity_code:string, activity_name:string, account_code:string, account_name:?string, description:string, unit:string, source_unit_price:float, volumes:array<string,float>, source_rapbs_id:string, absorption_percent:?float}>
     */
    private function mirrorRows(FiscalYear $baseYear, int $fundSourceId): array
    {
        $snapshot = $this->mirrorBudget->snapshot($fundSourceId, (int) $baseYear->year);
        // realization_fallback selalu terisi per baris (termasuk 0.0),
        // jadi ketersediaan data serapan dinilai dari jumlah realisasi.
        $realizationAvailable = array_sum($snapshot['realization']) > 0 || array_sum($snapshot['realization_fallback']) > 0;

        $rows = [];
        foreach ($snapshot['rows'] as $row) {
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
            $rapbsId = (string) $row['source_rapbs_id'];
            $direct = (float) ($snapshot['realization'][$rapbsId] ?? 0);
            $realized = $direct > 0 ? $direct : (float) ($snapshot['realization_fallback'][$rapbsId] ?? 0);

            $rows[] = [
                'program_code' => (string) $row['program_code'],
                'program_name' => (string) $row['program_name'],
                'sub_program_code' => (string) $row['subprogram_code'],
                'sub_program_name' => (string) $row['subprogram_name'],
                'activity_code' => (string) $row['activity_code'],
                'activity_name' => (string) $row['activity_name'],
                'account_code' => (string) $row['account_code'],
                'account_name' => ($row['account_name'] ?? '') !== '' ? (string) $row['account_name'] : null,
                'description' => (string) ($row['description'] ?: 'Tanpa uraian'),
                'unit' => (string) (ArkasMirrorResolver::field($payload, ['SATUAN']) ?? ''),
                'source_unit_price' => (float) (ArkasMirrorResolver::field($payload, ['HARGA_SATUAN']) ?? 0),
                'volumes' => $this->mirrorMonthlyVolumes($row, $payload),
                'source_rapbs_id' => $rapbsId,
                'absorption_percent' => $this->absorptionPercent($realized, (float) $row['amount'], $realizationAvailable),
            ];
        }

        return $rows;
    }

    /**
     * Volume per bulan dari rapbs_periode mirror (id_periode
     * 81–92 = Januari–Desember), dipetakan per id_rapbs.
     *
     * @return array<string, array<string, float>>
     */
    private function monthlyVolumesFromPeriods(): array
    {
        if (! Schema::connection('school')->hasTable('arkas_mirror_rapbs_periode')) {
            return [];
        }

        $map = [];
        foreach (DB::connection('school')->table('arkas_mirror_rapbs_periode')->get(['payload']) as $record) {
            $payload = json_decode((string) $record->payload, true);
            if (! is_array($payload)
                || (int) (ArkasMirrorResolver::field($payload, ['SOFT_DELETE', 'IS_DELETED']) ?? 0) === 1) {
                continue;
            }
            $month = $this->monthFromPeriodId((string) (ArkasMirrorResolver::field($payload, ['ID_PERIODE']) ?? ''));
            $rapbsId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS']) ?? '');
            if ($month === null || $rapbsId === '') {
                continue;
            }
            $map[$rapbsId] ??= $this->emptyVolumes();
            $map[$rapbsId][sprintf('vol_b%02d', $month)] += (float) (ArkasMirrorResolver::field($payload, ['VOLUME']) ?? 0);
        }

        return $map;
    }

    /**
     * Volume bulanan satu baris snapshot mirror: dari periods
     * bila ada, selain itu volume triwulan payload dibagi rata,
     * terakhir volume total dibagi rata 12 bulan.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $payload
     * @return array<string, float>
     */
    private function mirrorMonthlyVolumes(array $row, array $payload): array
    {
        $volumes = $this->emptyVolumes();
        $hasPeriod = false;
        foreach (($row['periods'] ?? []) as $period) {
            $month = (int) ($period['__MONTH_NUMBER'] ?? 0);
            if ($month < 1 || $month > 12) {
                continue;
            }
            $volumes[sprintf('vol_b%02d', $month)] += (float) (ArkasMirrorResolver::field($period, ['VOLUME']) ?? 0);
            $hasPeriod = true;
        }
        if ($hasPeriod) {
            return $volumes;
        }

        return $this->quarterVolumesToMonths($payload);
    }

    /**
     * Volume triwulan payload (VOL_TW1..4 / v1..v4) dibagi rata
     * ke 3 bulan triwulannya; bulan ketiga menampung sisa
     * pembulatan agar total triwulan tepat. Bila volume triwulan
     * tidak ada, volume total dibagi rata 12 bulan.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, float>
     */
    private function quarterVolumesToMonths(array $payload): array
    {
        $volumes = $this->emptyVolumes();
        $hasQuarter = false;
        for ($quarter = 1; $quarter <= 4; $quarter++) {
            $quarterVolume = ArkasMirrorResolver::field($payload, ['VOL_TW'.$quarter, 'v'.$quarter]);
            if ($quarterVolume === null || $quarterVolume === '') {
                continue;
            }
            $hasQuarter = true;
            $quarterVolume = (float) $quarterVolume;
            $first = round($quarterVolume / 3, 2);
            $volumes[sprintf('vol_b%02d', ($quarter - 1) * 3 + 1)] = $first;
            $volumes[sprintf('vol_b%02d', ($quarter - 1) * 3 + 2)] = $first;
            $volumes[sprintf('vol_b%02d', ($quarter - 1) * 3 + 3)] = round($quarterVolume - 2 * $first, 2);
        }
        if ($hasQuarter) {
            return $volumes;
        }

        $totalVolume = (float) (ArkasMirrorResolver::field($payload, ['VOLUME_TOTAL', 'VOLUME']) ?? 0);
        $share = round($totalVolume / 12, 2);
        for ($month = 1; $month <= 11; $month++) {
            $volumes[sprintf('vol_b%02d', $month)] = $share;
        }
        $volumes['vol_b12'] = round($totalVolume - 11 * $share, 2);

        return $volumes;
    }

    /**
     * Realisasi BELANJA per id_rapbs pada tahun basis (jalur
     * normalisasi) + flag ketersediaan data realisasi.
     *
     * @return array{0: array<string, float>, 1: bool}
     */
    private function normalizedRealization(int $fiscalYearId, int $fundSourceId): array
    {
        if (! Schema::connection('school')->hasTable('arkas_bku_rows')) {
            return [[], false];
        }

        $query = DB::connection('school')->table('arkas_bku_rows')
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('fund_source_id', $fundSourceId)
            ->where('category', 'BELANJA');
        if (! $query->exists()) {
            return [[], false];
        }

        $realization = [];
        $rows = $query
            ->selectRaw("json_extract(payload, '\$.ID_RAPBS') as rapbs_id, SUM(amount) as total")
            ->groupByRaw("json_extract(payload, '\$.ID_RAPBS')")
            ->get();
        foreach ($rows as $row) {
            if ($row->rapbs_id !== null && $row->rapbs_id !== '') {
                $realization[(string) $row->rapbs_id] = (float) $row->total;
            }
        }

        return [$realization, true];
    }

    /**
     * Peta kode → nama dari tabel referensi pusat (payload JSON).
     *
     * @param  array<int, string>  $nameKeys
     * @return array<string, string>
     */
    private function referenceNames(string $table, string $codeKey, array $nameKeys, int $year): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $query = DB::table($table);
        if (Schema::hasColumn($table, 'sx_tahun')) {
            $query->where('sx_tahun', $year);
        }

        $names = [];
        foreach ($query->get(['payload']) as $record) {
            $payload = json_decode((string) $record->payload, true);
            if (! is_array($payload)) {
                continue;
            }
            $code = trim((string) (ArkasMirrorResolver::field($payload, [$codeKey]) ?? ''), '.');
            $name = (string) (ArkasMirrorResolver::field($payload, $nameKeys) ?? '');
            if ($code !== '' && $name !== '') {
                $names[$code] = $name;
            }
        }

        return $names;
    }

    /** Persen serapan; null bila data realisasi tidak tersedia atau pagu 0. */
    private function absorptionPercent(float $realized, float $budget, bool $available): ?float
    {
        if (! $available || $budget <= 0) {
            return null;
        }

        return round($realized / $budget * 100, 2);
    }

    /** Harga rencana = harga tahun lalu × (1 + persen), rupiah penuh. */
    private function increasedPrice(float $sourcePrice, float $percent): float
    {
        return round($sourcePrice * (1 + $percent / 100));
    }

    /** @return Collection<int, RkasPlanItem> */
    private function increasableItems(RkasPlan $plan)
    {
        return $plan->items()
            ->where('source', 'tahun_lalu')
            ->whereNotNull('source_unit_price')
            ->get();
    }

    /** @return array<string, float> */
    private function emptyVolumes(): array
    {
        $volumes = [];
        for ($month = 1; $month <= 12; $month++) {
            $volumes[sprintf('vol_b%02d', $month)] = 0.0;
        }

        return $volumes;
    }

    private function monthFromPeriodId(string $periodId): ?int
    {
        $numericId = (int) $periodId;
        if ($numericId >= 81 && $numericId <= 92) {
            return $numericId - 80;
        }
        if ($numericId >= 1 && $numericId <= 12) {
            return $numericId;
        }

        return null;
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
