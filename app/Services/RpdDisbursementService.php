<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\RpdDocument;
use App\Models\RpdItem;
use App\Models\RpdRecipient;
use App\Support\ActiveSpjContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mesin susun RPD Pengajuan Pencairan (format dinas "Rincian
 * Penggunaan Dana"). Pola kerjanya meniru Rencana Belanja:
 * operator MEMILIH item dari RPD per triwulan (rencana RKAS pada
 * cermin ARKAS, dipecah per bulan lewat rapbs_periode) dan boleh
 * menyesuaikan jumlah penarikannya.
 *
 * Kelayakan item dihitung dengan semantik yang sama seperti
 * laporan RPD BOS pada Laporan Periode:
 *
 *   tersedia = rencana triwulan − realisasi BKU triwulan
 *              − jumlah yang sudah diajukan dokumen RPD lain
 *                (tahun + sumber dana sama, bulan beririsan)
 *
 * Item hanya boleh dipilih bila tersedia > 0, dan jumlah custom
 * tidak boleh melebihi tersedia. Realisasi dibaca dari BKU cermin
 * ARKAS (kategori BELANJA) yang tertaut ke baris rapbs.
 */
class RpdDisbursementService
{
    /**
     * Delapan kategori baku format dinas, berurutan tampil.
     * 'sub' = label kolom Rincian pada baris kategori,
     * 'rekap' = nama baris rekap 1.9–1.16.
     *
     * @var array<string,array{no:string,name:string,sub:string,rekap:string,cash_default:bool}>
     */
    public const CATEGORIES = [
        'persediaan' => ['no' => '1.1', 'name' => 'Persediaan', 'sub' => 'Habis pakai', 'rekap' => 'Total Persediaan', 'cash_default' => false],
        'perjalanan_dinas' => ['no' => '1.2', 'name' => 'Perjalanan Dinas', 'sub' => '', 'rekap' => 'Total Perjalanan Dinas', 'cash_default' => false],
        'pemeliharaan' => ['no' => '1.3', 'name' => 'Pemeliharaan', 'sub' => '', 'rekap' => 'Total Pemeliharaan', 'cash_default' => false],
        'utilitas' => ['no' => '1.4', 'name' => 'Koran, Listrik, Air,Telepon', 'sub' => 'Koran, Listrik, Air,Telepon', 'rekap' => 'Total Koran,Listrik, Air Telepon', 'cash_default' => false],
        'konsumsi' => ['no' => '1.5', 'name' => 'Makan dan Minum', 'sub' => 'Konsumsi', 'rekap' => 'Total Makan dan Minum', 'cash_default' => true],
        'jasa_kantor' => ['no' => '1.6', 'name' => 'Jasa Kantor', 'sub' => 'Honor / Upah / Sewa', 'rekap' => 'Total Jasa Kantor', 'cash_default' => false],
        'kib_b' => ['no' => '1.7', 'name' => 'Peralatan dan Mesin', 'sub' => 'Pengadaan Peralatan dan Mesin', 'rekap' => 'Total KIB B', 'cash_default' => false],
        'kib_e' => ['no' => '1.8', 'name' => 'Aset tetap Lainnya', 'sub' => 'Pengadaan Buku / Penunjang Perpustakaan', 'rekap' => 'Total Kib E', 'cash_default' => false],
    ];

    /** Kata kunci nama untuk kategori utilitas (di bawah 5.1.02.02). */
    private const UTILITY_KEYWORDS = ['listrik', 'token', 'koran', 'majalah', 'telepon', 'telkom', 'internet', 'paket data', 'air', 'pdam', 'pln'];

    /** Kode persis konsumsi (ditetapkan pengguna, sama seperti Kertas Kerja). */
    private const CONSUMPTION_CODES = ['5.1.02.01.01.0052', '5.1.02.01.01.0055'];

    private const CONSUMPTION_KEYWORDS = ['makanan dan minuman', 'makan minum', 'konsumsi'];

    public function __construct(
        private readonly ActiveSpjContext $context,
        private readonly ArkasMirrorBudgetService $budgets,
    ) {}

    /**
     * Buat dokumen baru pada konteks aktif dan bekukan kebutuhan
     * RKAS per bulan cakupannya dari cermin ARKAS.
     *
     * @param  array{quarter_label:string,start_month:int,sign_place:?string,sign_date:?string}  $data
     */
    public function createDocument(array $data): RpdDocument
    {
        $fiscalYearId = $this->context->fiscalYearId();
        $fundSourceId = $this->context->fundSourceId();
        $months = [$data['start_month'], $data['start_month'] + 1, $data['start_month'] + 2];
        $needs = $this->monthNeeds($fiscalYearId, $fundSourceId, $months);

        return RpdDocument::query()->create([
            'fiscal_year_id' => $fiscalYearId,
            'fund_source_id' => $fundSourceId,
            'quarter_label' => $data['quarter_label'],
            'start_month' => $data['start_month'],
            'need_month_1' => $needs[$months[0]] ?? 0,
            'need_month_2' => $needs[$months[1]] ?? 0,
            'need_month_3' => $needs[$months[2]] ?? 0,
            'sign_place' => $data['sign_place'] ?? null,
            'sign_date' => $data['sign_date'] ?? null,
            'created_by' => $this->context->actorId() ?: null,
        ]);
    }

    /** Segarkan kebutuhan beku dokumen dari cermin ARKAS terbaru. */
    public function refreshNeeds(RpdDocument $document): void
    {
        $needs = $this->monthNeeds((int) $document->fiscal_year_id, $document->fund_source_id === null ? null : (int) $document->fund_source_id, $document->months());
        $months = $document->months();
        $document->update([
            'need_month_1' => $needs[$months[0]] ?? 0,
            'need_month_2' => $needs[$months[1]] ?? 0,
            'need_month_3' => $needs[$months[2]] ?? 0,
        ]);
    }

    /**
     * Tambahkan item terpilih ke dokumen. Setiap pilihan
     * divalidasi terhadap kandidat segar: item harus masih
     * tersedia dan jumlah custom tidak melebihi sisa tersedia.
     *
     * @param  list<array{rapbs_id:string,amount:float}>  $selections
     * @return array{added:int,errors:list<string>}
     */
    public function addItems(RpdDocument $document, array $selections): array
    {
        $candidates = collect($this->candidates(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
            (int) $document->id,
        ))->keyBy('source_rapbs_id');
        $existing = $document->items()->pluck('source_rapbs_id')->all();
        $sort = (int) ($document->items()->max('sort_order') ?? 0);

        $added = 0;
        $errors = [];
        foreach ($selections as $selection) {
            $rapbsId = (string) ($selection['rapbs_id'] ?? '');
            $amount = (float) ($selection['amount'] ?? 0);
            $candidate = $candidates->get($rapbsId);
            if ($candidate === null) {
                $errors[] = 'Satu item tidak lagi tersedia pada cermin ARKAS dan dilewati.';

                continue;
            }
            if (in_array($rapbsId, $existing, true)) {
                $errors[] = "Item \"{$candidate['description']}\" sudah ada di dokumen ini.";

                continue;
            }
            if ($amount <= 0) {
                $errors[] = "Jumlah item \"{$candidate['description']}\" harus lebih dari nol.";

                continue;
            }
            if ($amount > (float) $candidate['available'] + 0.005) {
                $errors[] = "Jumlah item \"{$candidate['description']}\" melebihi sisa tersedia.";

                continue;
            }
            $sort++;
            RpdItem::query()->create([
                'rpd_document_id' => $document->id,
                'source_rapbs_id' => $rapbsId,
                'account_code' => $candidate['account_code'],
                'account_name' => $candidate['account_name'],
                'description' => $candidate['description'],
                'category_key' => $candidate['category_key'],
                'plan_amount' => $candidate['plan'],
                'realized_amount' => $candidate['realized'],
                'requested_amount' => $amount,
                'payment_type' => $candidate['payment_type'],
                'sort_order' => $sort,
            ]);
            $existing[] = $rapbsId;
            $added++;
        }

        return ['added' => $added, 'errors' => $errors];
    }

    /**
     * Perbarui satu item (jumlah custom, kategori, cara bayar,
     * kolom oranye penerima). Mengembalikan pesan galat atau null
     * bila berhasil. Jumlah divalidasi terhadap sisa tersedia
     * segar (rencana snapshot item − realisasi snapshot item −
     * klaim dokumen lain saat ini).
     *
     * @param  array{requested_amount:float,category_key:string,payment_type:string,recipient_account_number:?string,recipient_account_name:?string}  $data
     */
    public function updateItem(RpdDocument $document, RpdItem $item, array $data): ?string
    {
        $available = $this->availableFor($document, (string) $item->source_rapbs_id, (float) $item->plan_amount, (float) $item->realized_amount);
        if ($data['requested_amount'] <= 0) {
            return 'Jumlah penarikan harus lebih dari nol.';
        }
        if ($data['requested_amount'] > $available + 0.005) {
            return 'Jumlah penarikan melebihi sisa tersedia (Rp '.number_format($available, 0, ',', '.').').';
        }

        $item->update([
            'requested_amount' => $data['requested_amount'],
            'category_key' => $data['category_key'],
            'payment_type' => $data['payment_type'],
            'recipient_account_number' => $data['recipient_account_number'] ?? null,
            'recipient_account_name' => $data['recipient_account_name'] ?? null,
        ]);
        RpdRecipient::remember($data['recipient_account_name'] ?? null, $data['recipient_account_number'] ?? null);

        return null;
    }

    /**
     * Petakan satu baris anggaran ke kategori RPD dinas. Urutan
     * periksa penting: konsumsi (kode persis/kata kunci) sebelum
     * Persediaan; utilitas (kata kunci) sebelum Jasa Kantor.
     */
    public function categoryFor(string $accountCode, string $accountName, string $description = ''): string
    {
        $code = trim($accountCode, '.');
        $name = mb_strtolower($accountName.' '.$description);

        if (in_array($code, self::CONSUMPTION_CODES, true)
            || $this->containsAny($name, self::CONSUMPTION_KEYWORDS)) {
            return 'konsumsi';
        }
        if (str_starts_with($code, '5.1.02.04')) {
            return 'perjalanan_dinas';
        }
        if (str_starts_with($code, '5.1.02.03')) {
            return 'pemeliharaan';
        }
        if (str_starts_with($code, '5.2.02')) {
            return 'kib_b';
        }
        if (str_starts_with($code, '5.2')) {
            return 'kib_e';
        }
        if (str_starts_with($code, '5.1.02.02')) {
            return $this->containsAny($name, self::UTILITY_KEYWORDS) ? 'utilitas' : 'jasa_kantor';
        }
        if (str_starts_with($code, '5.1.01')) {
            return 'jasa_kantor';
        }

        return 'persediaan';
    }

    /**
     * Daftar kandidat item untuk tiga bulan cakupan, lengkap
     * dengan rencana, realisasi, klaim dokumen lain, dan sisa
     * tersedia. Baris tanpa alokasi pada cakupan tidak disertakan.
     *
     * @param  list<int>  $months
     * @return list<array<string,mixed>>
     */
    public function candidates(int $fiscalYearId, ?int $fundSourceId, array $months, ?int $excludeDocumentId = null): array
    {
        $year = (int) (FiscalYear::query()->find($fiscalYearId)?->year ?: now()->year);
        $fundSourceId = (int) ($fundSourceId ?? 0);
        if ($fundSourceId <= 0 || $months === []) {
            return [];
        }

        $quarter = intdiv($months[0] - 1, 3) + 1;
        $realization = $this->realizationByRapbs($months, $year, $fundSourceId);
        $claimed = $this->claimedByRapbs($fiscalYearId, $fundSourceId, $months, $excludeDocumentId);

        $candidates = [];
        foreach ($this->budgetRows($fundSourceId, $year) as $row) {
            $plan = $this->planForMonths($row, $months, $quarter);
            if ($plan <= 0) {
                continue;
            }
            $rapbsId = (string) ($row['source_rapbs_id'] ?? '');
            $realized = (float) ($realization[$rapbsId] ?? 0);
            $claimedAmount = (float) ($claimed[$rapbsId] ?? 0);
            $accountCode = (string) ($row['account_code'] ?? '');
            $accountName = (string) ($row['account_name'] ?? '');
            $description = trim((string) ($row['description'] ?? '')) ?: $accountName;
            $category = $this->categoryFor($accountCode, $accountName, $description);

            $candidates[] = [
                'source_rapbs_id' => $rapbsId,
                'account_code' => $accountCode,
                'account_name' => $accountName,
                'description' => $description,
                'activity_name' => (string) ($row['activity_name'] ?? ''),
                'plan' => $plan,
                'realized' => $realized,
                'claimed' => $claimedAmount,
                'available' => $plan - $realized - $claimedAmount,
                'category_key' => $category,
                'payment_type' => self::CATEGORIES[$category]['cash_default'] ? 'tunai' : 'non_tunai',
            ];
        }

        usort($candidates, fn (array $a, array $b): int => [$a['account_code'], $a['description']] <=> [$b['account_code'], $b['description']]);

        return $candidates;
    }

    /**
     * Kebutuhan RKAS per bulan cakupan (untuk dibekukan ke kepala
     * dokumen): pecahan berkoordinat bulan masuk bulannya; pecahan
     * yang hanya berkoordinat triwulan masuk bulan pertama
     * triwulan; baris tanpa pecahan terkoordinat memakai jumlah
     * tahunannya pada bulan pertama. Nilai beku dapat disunting
     * pengguna di halaman kerja sebelum dicetak.
     *
     * @param  list<int>  $months
     * @return array<int,float>
     */
    public function monthNeeds(int $fiscalYearId, ?int $fundSourceId, array $months): array
    {
        $needs = array_fill_keys($months, 0.0);
        $year = (int) (FiscalYear::query()->find($fiscalYearId)?->year ?: now()->year);
        $fundSourceId = (int) ($fundSourceId ?? 0);
        if ($fundSourceId <= 0) {
            return $needs;
        }
        $quarter = intdiv($months[0] - 1, 3) + 1;

        foreach ($this->budgetRows($fundSourceId, $year) as $row) {
            $hasCoordinated = false;
            $hasMatch = false;
            foreach ((array) ($row['periods'] ?? []) as $periodRow) {
                if (! is_array($periodRow)) {
                    continue;
                }
                $month = (int) ($periodRow['__MONTH_NUMBER'] ?? 0);
                $periodQuarter = (int) ($periodRow['__QUARTER_NUMBER'] ?? 0);
                if ($month > 0 || $periodQuarter > 0) {
                    $hasCoordinated = true;
                }
                if (in_array($month, $months, true)) {
                    $needs[$month] += (float) (ArkasMirrorResolver::field($periodRow, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
                    $hasMatch = true;
                } elseif ($month === 0 && $periodQuarter === $quarter) {
                    $needs[$months[0]] += (float) (ArkasMirrorResolver::field($periodRow, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
                    $hasMatch = true;
                }
            }
            if (! $hasCoordinated) {
                $needs[$months[0]] += (float) ($row['amount'] ?? 0);
            } elseif (! $hasMatch) {
                // Baris terkoordinat tanpa alokasi pada cakupan: nol.
            }
        }

        return $needs;
    }

    /**
     * Sisa tersedia satu item saat ini (untuk validasi simpan):
     * rencana − realisasi − klaim dokumen LAIN pada konteks dan
     * cakupan bulan dokumen pemilik item.
     */
    public function availableFor(RpdDocument $document, string $rapbsId, float $plan, float $realized): float
    {
        $claimed = $this->claimedByRapbs(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
            (int) $document->id,
        );

        return $plan - $realized - (float) ($claimed[$rapbsId] ?? 0);
    }

    /**
     * Rekap dokumen: total per kategori (urutan dinas), total
     * Tunai dan Non Tunai dari pilihan per item, grand total.
     *
     * @return array{categories:array<string,array{label:string,total:float,items:list<RpdItem>}>,cash:float,non_cash:float,grand:float}
     */
    public function recap(RpdDocument $document): array
    {
        $grouped = [];
        foreach (self::CATEGORIES as $key => $category) {
            $grouped[$key] = ['label' => $category['name'], 'total' => 0.0, 'items' => []];
        }
        $cash = 0.0;
        $nonCash = 0.0;
        foreach ($document->items->sortBy([['category_key', 'asc'], ['sort_order', 'asc'], ['id', 'asc']]) as $item) {
            $key = isset($grouped[$item->category_key]) ? $item->category_key : 'persediaan';
            $grouped[$key]['items'][] = $item;
            $grouped[$key]['total'] += (float) $item->requested_amount;
            if ($item->isCash()) {
                $cash += (float) $item->requested_amount;
            } else {
                $nonCash += (float) $item->requested_amount;
            }
        }
        // Susun ulang mengikuti urutan kategori dinas, bukan abjad.
        $ordered = [];
        foreach (self::CATEGORIES as $key => $category) {
            $ordered[$key] = $grouped[$key];
        }

        return [
            'categories' => $ordered,
            'cash' => $cash,
            'non_cash' => $nonCash,
            'grand' => $cash + $nonCash,
        ];
    }

    /**
     * Baris anggaran snapshot revisi sah terakhir untuk sumber
     * dana + tahun (pola yang sama dengan laporan berkala).
     *
     * @return Collection<int,array>
     */
    private function budgetRows(int $fundSourceId, int $year)
    {
        $revisions = $this->budgets->revisions($fundSourceId, $year);
        $latestApprovedId = collect($revisions)->where('status', 'approved')->last()['id'] ?? null;
        $snapshot = $this->budgets->snapshot($fundSourceId, $year, $latestApprovedId === null ? null : [$latestApprovedId]);

        return $snapshot['rows'] ?? collect();
    }

    /**
     * Rencana satu baris pada cakupan: jumlah pecahan periode
     * yang cocok (bulan dalam cakupan, atau pecahan khusus
     * triwulan itu); baris yang sama sekali tidak punya pecahan
     * terkoordinat memakai jumlah tahunan — semantik yang sama
     * dengan rpdData() pada SpjPeriodicReportPrintService.
     *
     * @param  list<int>  $months
     */
    private function planForMonths(array $row, array $months, int $quarter): float
    {
        $amount = 0.0;
        $hasCoordinated = false;
        $hasMatch = false;
        foreach ((array) ($row['periods'] ?? []) as $periodRow) {
            if (! is_array($periodRow)) {
                continue;
            }
            $month = (int) ($periodRow['__MONTH_NUMBER'] ?? 0);
            $periodQuarter = (int) ($periodRow['__QUARTER_NUMBER'] ?? 0);
            if ($month > 0 || $periodQuarter > 0) {
                $hasCoordinated = true;
            }
            if (in_array($month, $months, true) || ($month === 0 && $periodQuarter === $quarter)) {
                $hasMatch = true;
                $amount += (float) (ArkasMirrorResolver::field($periodRow, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
            }
        }
        if (! $hasCoordinated) {
            return (float) ($row['amount'] ?? 0);
        }

        return $hasMatch ? $amount : 0.0;
    }

    /**
     * Realisasi BKU per baris rapbs pada bulan cakupan
     * (kategori BELANJA saja), mengikuti rpdRealization().
     *
     * @param  list<int>  $months
     * @return array<string,float>
     */
    private function realizationByRapbs(array $months, int $year, int $fundSourceId): array
    {
        $periodToRapbs = [];
        foreach (DB::connection('school')->table('arkas_mirror_rapbs_periode')->get(['payload']) as $record) {
            $payload = json_decode((string) $record->payload, true);
            if (! is_array($payload)) {
                continue;
            }
            $periodId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS_PERIODE']) ?? '');
            $rapbsId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS']) ?? '');
            if ($periodId !== '' && $rapbsId !== '') {
                $periodToRapbs[$periodId] = $rapbsId;
            }
        }

        $placeholders = implode(',', array_fill(0, count($months), '?'));
        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw("CAST(strftime('%m', json_extract(payload, '$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
            ->get(['payload']);

        $map = [];
        foreach ($records as $record) {
            $payload = array_change_key_case(json_decode((string) $record->payload, true) ?? [], CASE_UPPER);
            $fund = (int) ($payload['ID_REF_SUMBER_DANA'] ?? 0);
            if ($fund > 0 && $fund !== $fundSourceId) {
                continue;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                continue;
            }
            $periodId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS_PERIODE']) ?? '');
            $rapbsId = $periodToRapbs[$periodId] ?? (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS']) ?? '');
            if ($rapbsId === '') {
                continue;
            }
            try {
                $month = (int) Carbon::parse((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''))->month;
            } catch (\Throwable) {
                continue;
            }
            if (! in_array($month, $months, true)) {
                continue;
            }
            $map[$rapbsId] = ($map[$rapbsId] ?? 0.0) + (float) ($payload['JUMLAH'] ?? 0);
        }

        return $map;
    }

    /**
     * Jumlah yang sudah diajukan dokumen RPD lain per baris
     * rapbs: dokumen pada tahun + sumber dana yang sama dengan
     * rentang bulan beririsan.
     *
     * @param  list<int>  $months
     * @return array<string,float>
     */
    private function claimedByRapbs(int $fiscalYearId, ?int $fundSourceId, array $months, ?int $excludeDocumentId): array
    {
        $documents = RpdDocument::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('fund_source_id', $fundSourceId)
            ->when($excludeDocumentId !== null, fn ($query) => $query->where('id', '!=', $excludeDocumentId))
            ->get()
            ->filter(function (RpdDocument $document) use ($months): bool {
                return array_intersect($document->months(), $months) !== [];
            });
        if ($documents->isEmpty()) {
            return [];
        }

        $claimed = [];
        $items = RpdItem::query()
            ->whereIn('rpd_document_id', $documents->pluck('id'))
            ->get(['source_rapbs_id', 'requested_amount']);
        foreach ($items as $item) {
            $claimed[$item->source_rapbs_id] = ($claimed[$item->source_rapbs_id] ?? 0.0) + (float) $item->requested_amount;
        }

        return $claimed;
    }

    /** @param list<string> $keywords */
    private function containsAny(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
