<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Baris rencana RKAS (editor Tahap 3): tambah item manual,
 * ubah volume per bulan + harga satuan, dan hapus item.
 * Semua mutasi hanya pada rencana berstatus draft dan
 * tercatat lewat OperationalAuditService. Master kegiatan +
 * rekening untuk item manual dibaca dari data tahun basis
 * (normalisasi arkas_rkas_items + referensi mirror), dengan
 * cadangan dari item yang sudah ada pada rencana.
 */
class RkasPlanItemService
{
    public function __construct(
        private readonly OperationalAuditService $audit,
        private readonly ArkasActivityHierarchyResolver $hierarchy,
        private readonly RkasPlanJuknisMapper $juknis,
    ) {}

    /**
     * Tambah item manual ke rencana draft. Item dari usulan
     * Rapor Pendidikan memakai jalur yang sama dengan
     * source 'rapor' dan langsung berpenanda prioritas;
     * kegiatan + rekening tetap dipilih operator dari
     * master tahun sebelumnya.
     *
     * @param  array{activity_code:string, account_code:string, description:string, unit:string, unit_price:float, volumes?:array<int, float>, source?:string}  $data
     *
     * @throws ValidationException
     */
    public function addManualItem(RkasPlan $plan, array $data, int $actorId): RkasPlanItem
    {
        $this->assertDraft($plan, 'ditambah itemnya');

        $activityCode = trim($data['activity_code'], '.');
        $accountCode = trim($data['account_code']);
        $description = trim($data['description']);
        $unit = trim($data['unit']);
        $unitPrice = (float) $data['unit_price'];
        $source = ($data['source'] ?? 'manual') === 'rapor' ? 'rapor' : 'manual';

        if ($activityCode === '' || $accountCode === '' || $description === '' || $unit === '' || $unitPrice <= 0) {
            throw ValidationException::withMessages([
                'item' => 'Item manual wajib memiliki kegiatan, rekening, uraian, satuan, dan harga satuan lebih dari 0.',
            ]);
        }

        $master = $this->masterOptions($plan);
        $activity = collect($master['activities'])->firstWhere('code', $activityCode);
        if ($activity === null) {
            throw ValidationException::withMessages([
                'item' => 'Kegiatan '.$activityCode.' tidak ditemukan pada master tahun sebelumnya.',
            ]);
        }
        $account = collect($master['accounts'])->firstWhere('code', $accountCode);
        if ($account === null) {
            throw ValidationException::withMessages([
                'item' => 'Rekening '.$accountCode.' tidak ditemukan pada master tahun sebelumnya.',
            ]);
        }

        $volumes = [];
        for ($month = 1; $month <= 12; $month++) {
            $volume = (float) ($data['volumes'][$month] ?? 0);
            if ($volume < 0) {
                throw ValidationException::withMessages([
                    'item' => 'Volume bulan tidak boleh negatif.',
                ]);
            }
            $volumes[sprintf('vol_b%02d', $month)] = round($volume, 2);
        }

        $item = $plan->items()->create([
            'program_code' => $activity['program_code'],
            'program_name' => $activity['program_name'],
            'sub_program_code' => $activity['sub_program_code'],
            'sub_program_name' => $activity['sub_program_name'],
            'activity_code' => $activity['code'],
            'activity_name' => $activity['name'],
            'account_code' => $account['code'],
            'account_name' => $account['name'],
            'description' => $description,
            'unit' => $unit,
            'unit_price' => round($unitPrice, 2),
            ...$volumes,
            'source' => $source,
            'priority_flag' => $source === 'rapor',
            'juknis_component' => $this->juknis->componentFor($account['code']),
            'sort_order' => (int) $plan->items()->max('sort_order') + 1,
        ]);

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_add',
            'Menambah item '.($source === 'rapor' ? 'dari usulan Rapor Pendidikan' : 'manual').' "'.$description.'" ('.$activity['code'].' · '.$account['code'].
            ', total Rp '.number_format($item->totalAmount(), 0, ',', '.').') pada rencana RKAS.',
        );

        return $item;
    }

    /**
     * Ubah volume satu bulan dan/atau harga satuan satu item.
     * Nilai null berarti tidak diubah.
     *
     * @throws ValidationException
     */
    public function updateItem(RkasPlanItem $item, ?int $month, ?float $volume, ?float $unitPrice, int $actorId): RkasPlanItem
    {
        $item->loadMissing('plan');
        $plan = $item->plan;
        $this->assertDraft($plan, 'diubah itemnya');

        if ($month !== null) {
            if ($month < 1 || $month > 12 || $volume === null || $volume < 0) {
                throw ValidationException::withMessages([
                    'item' => 'Volume bulan harus berupa angka tidak negatif.',
                ]);
            }
            $item->{sprintf('vol_b%02d', $month)} = round($volume, 2);
        }
        if ($unitPrice !== null) {
            if ($unitPrice <= 0) {
                throw ValidationException::withMessages([
                    'item' => 'Harga satuan harus lebih dari 0.',
                ]);
            }
            $item->unit_price = round($unitPrice, 2);
        }
        $item->save();

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_update',
            'Mengubah item "'.$item->description.'" pada rencana RKAS (total kini Rp '.
            number_format($item->totalAmount(), 0, ',', '.').').',
        );

        return $item;
    }

    /**
     * Hapus satu item dari rencana draft.
     *
     * @throws ValidationException
     */
    public function deleteItem(RkasPlanItem $item, int $actorId): void
    {
        $item->loadMissing('plan');
        $plan = $item->plan;
        $this->assertDraft($plan, 'dihapus itemnya');

        $description = $item->description;
        $total = $item->totalAmount();
        $item->delete();

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_delete',
            'Menghapus item "'.$description.'" (total Rp '.number_format($total, 0, ',', '.').') dari rencana RKAS.',
        );
    }

    /**
     * Master kegiatan + rekening tahun basis untuk item manual.
     * Kegiatan dari normalisasi arkas_rkas_items tahun basis
     * (nama program/sub dari referensi mirror), rekening dari
     * arkas_mirror_ref_rekening; keduanya dilengkapi dari item
     * yang sudah ada pada rencana agar tetap tersedia sesudah
     * rekomendasi disalin dari snapshot mirror.
     *
     * @return array{activities: array<int, array{code:string, name:string, program_code:string, program_name:string, sub_program_code:string, sub_program_name:string}>, accounts: array<int, array{code:string, name:?string}>}
     */
    public function masterOptions(RkasPlan $plan): array
    {
        $plan->loadMissing(['items', 'baseFiscalYear', 'fiscalYear']);
        $activities = [];
        $accounts = [];

        $baseYear = $plan->baseFiscalYear ?? $this->fallbackBaseYear($plan);
        if ($baseYear !== null) {
            $activities = $this->normalizedActivities($baseYear, (int) $plan->fund_source_id);
            $accounts = $this->referenceAccounts((int) $baseYear->year);
            foreach ($this->normalizedAccountCodes($baseYear, (int) $plan->fund_source_id) as $code) {
                if (! isset($accounts[$code])) {
                    $accounts[$code] = ['code' => $code, 'name' => null];
                }
            }
        }

        foreach ($plan->items as $item) {
            $activityCode = trim((string) $item->activity_code, '.');
            if ($activityCode !== '' && ! isset($activities[$activityCode])) {
                $activities[$activityCode] = [
                    'code' => $activityCode,
                    'name' => (string) $item->activity_name,
                    'program_code' => (string) $item->program_code,
                    'program_name' => (string) $item->program_name,
                    'sub_program_code' => (string) $item->sub_program_code,
                    'sub_program_name' => (string) $item->sub_program_name,
                ];
            }
            $accountCode = trim((string) $item->account_code);
            if ($accountCode !== '' && ! isset($accounts[$accountCode])) {
                $accounts[$accountCode] = [
                    'code' => $accountCode,
                    'name' => $item->account_name !== null && $item->account_name !== '' ? (string) $item->account_name : null,
                ];
            }
        }

        ksort($activities);
        ksort($accounts);

        return [
            'activities' => array_values($activities),
            'accounts' => array_values($accounts),
        ];
    }

    /**
     * Daftar masalah kelengkapan yang memblokir finalisasi:
     * rencana tanpa item, item tanpa rekening/satuan/harga,
     * dan triwulan yang kosong (tidak ada volume sama sekali).
     *
     * @return array<int, string>
     */
    public function completenessIssues(RkasPlan $plan): array
    {
        $plan->loadMissing('items');
        $issues = [];

        if ($plan->items->isEmpty()) {
            $issues[] = 'Rencana belum memiliki item.';

            return $issues;
        }

        foreach ($plan->items as $item) {
            $missing = [];
            if (trim((string) $item->account_code) === '') {
                $missing[] = 'rekening';
            }
            if (trim((string) $item->unit) === '') {
                $missing[] = 'satuan';
            }
            if ((float) $item->unit_price <= 0) {
                $missing[] = 'harga satuan';
            }
            if ($missing !== []) {
                $issues[] = 'Item "'.$item->description.'" belum memiliki '.implode(', ', $missing).'.';
            }
        }

        for ($quarter = 1; $quarter <= 4; $quarter++) {
            $hasVolume = false;
            foreach ($plan->items as $item) {
                for ($offset = 0; $offset < 3; $offset++) {
                    if ($item->monthVolume(($quarter - 1) * 3 + $offset + 1) > 0) {
                        $hasVolume = true;
                        break 2;
                    }
                }
            }
            if (! $hasVolume) {
                $issues[] = 'Triwulan '.$quarter.' kosong (tidak ada volume item).';
            }
        }

        return $issues;
    }

    /**
     * Kegiatan unik dari normalisasi tahun basis, dilengkapi
     * nama program/sub program dari referensi mirror.
     *
     * @return array<string, array{code:string, name:string, program_code:string, program_name:string, sub_program_code:string, sub_program_name:string}>
     */
    private function normalizedActivities(FiscalYear $baseYear, int $fundSourceId): array
    {
        if (! Schema::connection('school')->hasTable('arkas_rkas_items')) {
            return [];
        }

        $records = DB::connection('school')->table('arkas_rkas_items')
            ->where('fiscal_year_id', $baseYear->id)
            ->where('fund_source_id', $fundSourceId)
            ->orderBy('activity_code')
            ->get(['activity_code', 'activity_name', 'payload']);

        $hierarchyNames = $this->referenceNames('arkas_mirror_ref_kode', 'ID_KODE', ['URAIAN_KODE', 'NAMA'], (int) $baseYear->year);

        $activities = [];
        foreach ($records as $record) {
            $activityCode = trim((string) $record->activity_code, '.');
            if ($activityCode === '' || isset($activities[$activityCode])) {
                continue;
            }
            $payload = json_decode((string) $record->payload, true);
            $payload = is_array($payload) ? $payload : [];
            $codes = $this->hierarchy->codesForActivity($activityCode);
            $programCode = trim((string) (ArkasMirrorResolver::field($payload, ['KODE_PROGRAM']) ?: $codes['program_code']), '.');
            $subProgramCode = trim((string) (ArkasMirrorResolver::field($payload, ['KODE_SUB_PROGRAM']) ?: $codes['sub_program_code']), '.');

            $activities[$activityCode] = [
                'code' => $activityCode,
                'name' => (string) ($record->activity_name ?: 'Kegiatan belum diisi'),
                'program_code' => $programCode,
                'program_name' => (string) (ArkasMirrorResolver::field($payload, ['NAMA_PROGRAM']) ?: ($hierarchyNames[$programCode] ?? '')),
                'sub_program_code' => $subProgramCode,
                'sub_program_name' => (string) (ArkasMirrorResolver::field($payload, ['NAMA_SUB_PROGRAM']) ?: ($hierarchyNames[$subProgramCode] ?? '')),
            ];
        }

        return $activities;
    }

    /**
     * Kode rekening unik dari normalisasi tahun basis (nama
     * dilengkapi dari referensi bila tersedia).
     *
     * @return array<int, string>
     */
    private function normalizedAccountCodes(FiscalYear $baseYear, int $fundSourceId): array
    {
        if (! Schema::connection('school')->hasTable('arkas_rkas_items')) {
            return [];
        }

        return DB::connection('school')->table('arkas_rkas_items')
            ->where('fiscal_year_id', $baseYear->id)
            ->where('fund_source_id', $fundSourceId)
            ->distinct()
            ->pluck('account_code')
            ->map(fn ($code): string => trim((string) $code))
            ->filter(fn (string $code): bool => $code !== '')
            ->values()
            ->all();
    }

    /**
     * Rekening dari referensi mirror tahun basis.
     *
     * @return array<string, array{code:string, name:?string}>
     */
    private function referenceAccounts(int $year): array
    {
        $names = $this->referenceNames('arkas_mirror_ref_rekening', 'KODE_REKENING', ['NAMA_REKENING', 'URAIAN_REKENING', 'NAMA'], $year);

        $accounts = [];
        foreach ($names as $code => $name) {
            $accounts[$code] = ['code' => $code, 'name' => $name !== '' ? $name : null];
        }

        return $accounts;
    }

    /**
     * Peta kode → nama dari tabel referensi pusat (payload
     * JSON), pola yang sama dengan RkasPlanRecommendationService.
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

    /** Tahun basis cadangan bila rencana belum mencatatnya. */
    private function fallbackBaseYear(RkasPlan $plan): ?FiscalYear
    {
        $target = $plan->fiscalYear;
        if ($target === null) {
            return null;
        }

        return FiscalYear::query()
            ->where('fund_source_id', $target->fund_source_id)
            ->where('year', '<', (int) $target->year)
            ->orderByDesc('year')
            ->first();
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
