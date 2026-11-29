<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\RpdDocument;
use App\Models\RpdItem;
use App\Models\RpdPlan;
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
     * Susun pilihan dari pemilih menjadi daftar alokasi siap
     * simpan, divalidasi terhadap kandidat segar: item harus
     * masih ada di cermin, totalnya (volume × harga satuan, atau
     * jumlah langsung bila harga satuan RKAS kosong) harus > 0
     * dan tidak melebihi sisa tersedia.
     *
     * @param  list<array{rapbs_id:string,volume:float,amount:float}>  $selections
     * @return array{items:list<array<string,mixed>>,errors:list<string>}
     */
    public function stageSelection(RpdDocument $document, array $selections, ?int $excludePlanId = null): array
    {
        $candidates = collect($this->candidates(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
            $excludePlanId,
        ))->keyBy('source_rapbs_id');

        $items = [];
        $errors = [];
        foreach ($selections as $selection) {
            $rapbsId = (string) ($selection['rapbs_id'] ?? '');
            $candidate = $candidates->get($rapbsId);
            if ($candidate === null) {
                $errors[] = 'Satu item tidak lagi tersedia pada cermin ARKAS dan dilewati.';

                continue;
            }
            $volume = (float) ($selection['volume'] ?? 0);
            $amount = (float) $candidate['unit_price'] > 0
                ? $volume * (float) $candidate['unit_price']
                : (float) ($selection['amount'] ?? 0);
            if ($amount <= 0) {
                $errors[] = "Jumlah rencana item \"{$candidate['description']}\" harus lebih dari nol.";

                continue;
            }
            // Validasi utama dalam JUMLAH item: jlh rencana tidak
            // boleh melebihi sisa item (bukan hanya sisa rupiah).
            if ((float) $candidate['unit_price'] > 0 && $candidate['available_qty'] !== null
                && $volume > (float) $candidate['available_qty'] + 0.000001) {
                $sisaItem = rtrim(rtrim(number_format(max(0, (float) $candidate['available_qty']), 2, ',', '.'), '0'), ',');
                $errors[] = "Jlh rencana item \"{$candidate['description']}\" melebihi sisa item (tersisa {$sisaItem} {$candidate['unit']}).";

                continue;
            }
            if ($amount > (float) $candidate['available'] + 0.005) {
                $errors[] = "Total item \"{$candidate['description']}\" (Rp ".number_format($amount, 0, ',', '.').') melebihi sisa tersedia (Rp '.number_format((float) $candidate['available'], 0, ',', '.').').';

                continue;
            }
            $items[] = array_merge($candidate, ['volume' => $volume, 'amount' => $amount]);
        }

        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * Kategori baris rencana dari item-itemnya: kategori bersama
     * bila seragam; bila campuran, kategori item beralokasi
     * terbesar yang menentukan (satu baris rencana tercetak di
     * bawah satu kategori dinas).
     *
     * @param  list<array<string,mixed>>  $stagedItems
     */
    public function deriveCategory(array $stagedItems): string
    {
        $categories = collect($stagedItems)->pluck('category_key')->unique();
        if ($categories->count() === 1) {
            return (string) $categories->first();
        }

        return (string) (collect($stagedItems)->sortByDesc('amount')->first()['category_key'] ?? 'persediaan');
    }

    /**
     * Cara bayar bawaan baris rencana: Tunai bila kategorinya
     * Konsumsi (mengikuti contoh format dinas), selain itu
     * Non Tunai. Tetap dapat diubah pengguna di form.
     *
     * @param  list<array<string,mixed>>  $stagedItems
     */
    public function defaultPaymentFor(array $stagedItems): string
    {
        return self::CATEGORIES[$this->deriveCategory($stagedItems)]['cash_default'] ? 'tunai' : 'non_tunai';
    }

    /**
     * Simpan baris Rencana Belanja baru beserta alokasi itemnya.
     * Jumlah baris adalah kalkulasi item terpilih.
     *
     * @param  list<array<string,mixed>>  $stagedItems
     * @param  array{description:string,payment_type:string,recipient_account_number:?string,recipient_account_name:?string}  $fields
     */
    public function createPlan(RpdDocument $document, array $stagedItems, array $fields): RpdPlan
    {
        $plan = RpdPlan::query()->create([
            'rpd_document_id' => $document->id,
            'description' => $fields['description'],
            'category_key' => $this->deriveCategory($stagedItems),
            'payment_type' => $fields['payment_type'],
            'recipient_account_number' => $fields['recipient_account_number'] ?? null,
            'recipient_account_name' => $fields['recipient_account_name'] ?? null,
            'amount' => collect($stagedItems)->sum('amount'),
            'sort_order' => (int) ($document->plans()->max('sort_order') ?? 0) + 1,
        ]);
        $this->storeAllocations($document, $plan, $stagedItems);
        RpdRecipient::remember($fields['recipient_account_name'] ?? null, $fields['recipient_account_number'] ?? null);

        return $plan;
    }

    /**
     * Perbarui baris rencana: alokasi item diganti seluruhnya
     * dengan pilihan baru (tervalidasi di luar, dengan rencana
     * ini dikecualikan dari klaim), jumlah + kategori dihitung
     * ulang.
     *
     * @param  list<array<string,mixed>>  $stagedItems
     * @param  array{description:string,payment_type:string,recipient_account_number:?string,recipient_account_name:?string}  $fields
     */
    public function updatePlan(RpdDocument $document, RpdPlan $plan, array $stagedItems, array $fields): void
    {
        $plan->items()->delete();
        $this->storeAllocations($document, $plan, $stagedItems);
        $plan->update([
            'description' => $fields['description'],
            'category_key' => $this->deriveCategory($stagedItems),
            'payment_type' => $fields['payment_type'],
            'recipient_account_number' => $fields['recipient_account_number'] ?? null,
            'recipient_account_name' => $fields['recipient_account_name'] ?? null,
            'amount' => collect($stagedItems)->sum('amount'),
        ]);
        RpdRecipient::remember($fields['recipient_account_name'] ?? null, $fields['recipient_account_number'] ?? null);
    }

    /**
     * Susun ulang urutan baris rencana dalam satu grup kategori
     * (seret & letakkan pada halaman dokumen). Slot sort_order
     * yang sudah dipakai grup itu dipertahankan; hanya pemilik
     * tiap slot yang ditukar mengikuti urutan baru, sehingga
     * grup kategori lain tidak tersentuh. Urutan ini yang dibaca
     * recap() sehingga cetak dinas dan Excel ikut berubah.
     *
     * @param  list<int>  $orderedPlanIds
     */
    public function reorderPlans(RpdDocument $document, string $categoryKey, array $orderedPlanIds): void
    {
        $group = $document->plans()
            ->where('category_key', $categoryKey)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $ordered = collect($orderedPlanIds)->map(fn ($id) => (int) $id)->values();
        if ($group->count() !== $ordered->count()
            || $group->pluck('id')->sort()->values()->all() !== $ordered->sort()->values()->all()) {
            throw new \InvalidArgumentException('Daftar urutan tidak cocok dengan baris rencana pada grup kategori ini.');
        }

        $slots = $group->pluck('sort_order')->all();
        foreach ($ordered as $i => $planId) {
            $plan = $group->firstWhere('id', $planId);
            if ($plan !== null && (int) $plan->sort_order !== (int) $slots[$i]) {
                $plan->update(['sort_order' => $slots[$i]]);
            }
        }
    }

    /** @param list<array<string,mixed>> $stagedItems */
    private function storeAllocations(RpdDocument $document, RpdPlan $plan, array $stagedItems): void
    {
        $sort = 0;
        foreach ($stagedItems as $staged) {
            $sort++;
            RpdItem::query()->create([
                'rpd_document_id' => $document->id,
                'rpd_plan_id' => $plan->id,
                'source_rapbs_id' => $staged['source_rapbs_id'],
                'account_code' => $staged['account_code'],
                'account_name' => $staged['account_name'],
                'description' => $staged['description'],
                'category_key' => $staged['category_key'],
                'plan_amount' => $staged['plan'],
                'realized_amount' => $staged['realized'],
                'volume' => $staged['volume'],
                'unit' => $staged['unit'],
                'unit_price' => $staged['unit_price'],
                'requested_amount' => $staged['amount'],
                'sort_order' => $sort,
            ]);
        }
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
     * dengan rencana, realisasi, klaim rencana lain, sisa
     * tersedia, dan volume/satuan/harga satuan RKAS (untuk kolom
     * pemilih Rencana Belanja). Baris tanpa alokasi pada cakupan
     * tidak disertakan. $excludePlanId mengecualikan alokasi satu
     * baris rencana (saat baris itu diubah) dari klaim.
     *
     * @param  list<int>  $months
     * @return list<array<string,mixed>>
     */
    public function candidates(int $fiscalYearId, ?int $fundSourceId, array $months, ?int $excludePlanId = null): array
    {
        $year = (int) (FiscalYear::query()->find($fiscalYearId)?->year ?: now()->year);
        $fundSourceId = (int) ($fundSourceId ?? 0);
        if ($fundSourceId <= 0 || $months === []) {
            return [];
        }

        $quarter = intdiv($months[0] - 1, 3) + 1;
        $realization = $this->realizationByRapbs($months, $year, $fundSourceId);
        $claimed = $this->claimedByRapbs($fiscalYearId, $fundSourceId, $months, $excludePlanId);

        $candidates = [];
        foreach ($this->budgetRows($fundSourceId, $year) as $row) {
            $details = $this->periodDetails($row, $months, $quarter);
            if ($details['plan'] <= 0) {
                continue;
            }
            $rapbsId = (string) ($row['source_rapbs_id'] ?? '');
            $realized = (float) ($realization[$rapbsId] ?? 0);
            $claimedAmount = (float) ($claimed[$rapbsId] ?? 0);
            $accountCode = (string) ($row['account_code'] ?? '');
            $accountName = (string) ($row['account_name'] ?? '');
            $description = trim((string) ($row['description'] ?? '')) ?: $accountName;
            $category = $this->categoryFor($accountCode, $accountName, $description);

            $available = $details['plan'] - $realized - $claimedAmount;
            $candidates[] = [
                'source_rapbs_id' => $rapbsId,
                'account_code' => $accountCode,
                'account_name' => $accountName,
                'description' => $description,
                'activity_name' => (string) ($row['activity_name'] ?? ''),
                'plan' => $details['plan'],
                'volume' => $details['volume'],
                'unit' => $details['unit'],
                'unit_price' => $details['unit_price'],
                'realized' => $realized,
                'claimed' => $claimedAmount,
                'available' => $available,
                // Sisa JUMLAH item (bukan rupiah): realisasi dan
                // klaim tercatat dalam rupiah, jadi sisa jumlah
                // diturunkan dari sisa rupiah dibagi harga satuan.
                // Tanpa harga satuan RKAS, jumlah tidak bermakna.
                'available_qty' => $details['unit_price'] > 0 ? $available / $details['unit_price'] : null,
                'category_key' => $category,
                'payment_type' => self::CATEGORIES[$category]['cash_default'] ? 'tunai' : 'non_tunai',
            ];
        }

        // Item yang sisanya sudah 0 (habis) selalu paling belakang;
        // selebihnya urut kode rekening lalu uraian.
        usort($candidates, fn (array $a, array $b): int => [
            $a['available'] <= 0 ? 1 : 0, $a['account_code'], $a['description'],
        ] <=> [
            $b['available'] <= 0 ? 1 : 0, $b['account_code'], $b['description'],
        ]);

        return $candidates;
    }

    /**
     * Rencana + volume + satuan + harga satuan satu baris pada
     * cakupan, mengikuti semantik rpdData(): pecahan periode yang
     * cocok (bulan dalam cakupan atau pecahan khusus triwulan)
     * yang dipakai; baris tanpa pecahan terkoordinat memakai
     * payload tahunan; baris terkoordinat tanpa pecahan cocok
     * bernilai nol.
     *
     * @param  list<int>  $months
     * @return array{plan:float,volume:float,unit:string,unit_price:float}
     */
    private function periodDetails(array $row, array $months, int $quarter): array
    {
        $plan = 0.0;
        $volume = 0.0;
        $unit = '';
        $unitPrice = 0.0;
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
            if (! (in_array($month, $months, true) || ($month === 0 && $periodQuarter === $quarter))) {
                continue;
            }
            $hasMatch = true;
            $plan += (float) (ArkasMirrorResolver::field($periodRow, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
            $volume += (float) (ArkasMirrorResolver::field($periodRow, ['VOLUME', 'VOLUME_TOTAL']) ?? 0);
            if ($unit === '') {
                $unit = (string) (ArkasMirrorResolver::field($periodRow, ['SATUAN', 'UNIT']) ?? '');
            }
            if ($unitPrice <= 0.0) {
                $unitPrice = (float) (ArkasMirrorResolver::field($periodRow, ['HARGA_SATUAN']) ?? 0);
            }
        }

        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        if (! $hasCoordinated) {
            return [
                'plan' => (float) ($row['amount'] ?? 0),
                'volume' => (float) (ArkasMirrorResolver::field($payload, ['VOLUME_TOTAL', 'VOLUME']) ?? 0),
                'unit' => (string) (ArkasMirrorResolver::field($payload, ['SATUAN', 'UNIT']) ?? ''),
                'unit_price' => (float) (ArkasMirrorResolver::field($payload, ['HARGA_SATUAN']) ?? 0),
            ];
        }
        if (! $hasMatch) {
            return ['plan' => 0.0, 'volume' => 0.0, 'unit' => '', 'unit_price' => 0.0];
        }
        if ($unit === '') {
            $unit = (string) (ArkasMirrorResolver::field($payload, ['SATUAN', 'UNIT']) ?? '');
        }
        if ($unitPrice <= 0.0) {
            $unitPrice = (float) (ArkasMirrorResolver::field($payload, ['HARGA_SATUAN']) ?? 0);
        }

        return ['plan' => $plan, 'volume' => $volume, 'unit' => $unit, 'unit_price' => $unitPrice];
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
     * Rekap dokumen dari baris Rencana Belanja: total per
     * kategori (urutan dinas), total Tunai dan Non Tunai dari
     * cara bayar per baris rencana, grand total.
     *
     * @return array{categories:array<string,array{label:string,total:float,plans:list<RpdPlan>}>,cash:float,non_cash:float,grand:float}
     */
    public function recap(RpdDocument $document): array
    {
        $grouped = [];
        foreach (self::CATEGORIES as $key => $category) {
            $grouped[$key] = ['label' => $category['name'], 'total' => 0.0, 'plans' => []];
        }
        $cash = 0.0;
        $nonCash = 0.0;
        foreach ($document->plans->sortBy([['sort_order', 'asc'], ['id', 'asc']]) as $plan) {
            $key = isset($grouped[$plan->category_key]) ? $plan->category_key : 'persediaan';
            $grouped[$key]['plans'][] = $plan;
            $grouped[$key]['total'] += (float) $plan->amount;
            if ($plan->isCash()) {
                $cash += (float) $plan->amount;
            } else {
                $nonCash += (float) $plan->amount;
            }
        }

        return [
            'categories' => $grouped,
            'cash' => $cash,
            'non_cash' => $nonCash,
            'grand' => $cash + $nonCash,
        ];
    }

    /**
     * Validasi baca-saja: bandingkan snapshot item rencana yang
     * sudah tersimpan (rpd_items) dengan baris yang sama pada
     * revisi ARKAS terakhir (aturan latestRevisionId — sama
     * dengan pemilih item). Hasilnya hanya peringatan visual di
     * halaman kerja; tidak memblokir simpan, ubah, hapus, cetak,
     * maupun ekspor.
     *
     * Kunci pencocokan item, berurutan: ID_RAPBS persis; lalu
     * identitas pos kode rekening + uraian (revisi ARKAS memberi
     * ID_RAPBS baru untuk item yang sama, sehingga ID saja tidak
     * cukup); terakhir uraian saja agar perubahan kode rekening
     * tetap tertangkap. Bila beberapa baris cocok pada satu
     * tingkat, dipilih baris dengan perbedaan paling sedikit
     * agar baris kembar (kode + uraian sama pada kegiatan lain)
     * tidak menimbulkan peringatan palsu.
     *
     * Jenis perbedaan: item tidak lagi ditemukan; kode rekening
     * berubah; harga satuan berubah; rencana ARKAS pada bulan
     * cakupan berubah (volume dan/atau jumlah); jumlah rencana
     * item kini melebihi rencana ARKAS terbaru.
     *
     * @return array{items:array<int,array{status:string,issues:list<array{type:string,message:string}>}>,different_count:int,missing_count:int,total_items:int}
     */
    public function validatePlanItems(RpdDocument $document): array
    {
        $document->loadMissing('plans.items');
        $items = $document->plans->flatMap(fn (RpdPlan $plan) => $plan->items);
        $result = ['items' => [], 'different_count' => 0, 'missing_count' => 0, 'total_items' => $items->count()];
        if ($items->isEmpty()) {
            return $result;
        }

        $fundSourceId = (int) ($document->fund_source_id ?? 0);
        $year = (int) (FiscalYear::query()->find($document->fiscal_year_id)?->year ?: now()->year);
        $months = $document->months();
        $quarter = intdiv($months[0] - 1, 3) + 1;

        // Indeks baris revisi terakhir dimuat sekali (snapshot
        // ter-cache per request dan sudah dipakai pemilih item),
        // lalu dipetakan di memori — tanpa query per item.
        $byRapbsId = [];
        $byIdentity = [];
        $byDescription = [];
        foreach ($this->budgetRows($fundSourceId, $year) as $row) {
            $description = trim((string) ($row['description'] ?? '')) ?: (string) ($row['account_name'] ?? '');
            $normalized = $this->normalizeDescription($description);
            $rapbsId = (string) ($row['source_rapbs_id'] ?? '');
            if ($rapbsId !== '') {
                $byRapbsId[$rapbsId] = $row;
            }
            $byIdentity[trim((string) ($row['account_code'] ?? '')).'|'.$normalized][] = $row;
            $byDescription[$normalized][] = $row;
        }

        foreach ($items as $item) {
            $issues = $this->planItemIssues($item, $byRapbsId, $byIdentity, $byDescription, $months, $quarter);
            $missing = collect($issues)->contains(fn (array $issue): bool => $issue['type'] === 'missing');
            $result['items'][(int) $item->id] = [
                'status' => $missing ? 'missing' : ($issues === [] ? 'ok' : 'different'),
                'issues' => $issues,
            ];
            if ($issues !== []) {
                $result['different_count']++;
            }
            if ($missing) {
                $result['missing_count']++;
            }
        }

        return $result;
    }

    /**
     * Daftar perbedaan satu item rencana terhadap baris ARKAS
     * kini; kosong berarti sesuai.
     *
     * @param  array<string,array>  $byRapbsId
     * @param  array<string,list<array>>  $byIdentity
     * @param  array<string,list<array>>  $byDescription
     * @param  list<int>  $months
     * @return list<array{type:string,message:string}>
     */
    private function planItemIssues(RpdItem $item, array $byRapbsId, array $byIdentity, array $byDescription, array $months, int $quarter): array
    {
        $exact = $byRapbsId[(string) $item->source_rapbs_id] ?? null;
        if ($exact !== null) {
            return $this->comparePlanItem($item, $exact, $months, $quarter);
        }

        $normalized = $this->normalizeDescription((string) $item->description);
        $identityKey = trim((string) $item->account_code).'|'.$normalized;
        foreach ([$byIdentity[$identityKey] ?? [], $byDescription[$normalized] ?? []] as $matches) {
            if ($matches === []) {
                continue;
            }
            $best = null;
            foreach ($matches as $row) {
                $issues = $this->comparePlanItem($item, $row, $months, $quarter);
                if ($best === null || count($issues) < count($best)) {
                    $best = $issues;
                }
                if ($best === []) {
                    break;
                }
            }

            return $best ?? [];
        }

        return [['type' => 'missing', 'message' => 'Item ini tidak lagi ditemukan pada revisi ARKAS terakhir.']];
    }

    /**
     * Bandingkan snapshot satu item dengan satu baris ARKAS kini
     * pada bulan cakupan dokumen.
     *
     * @param  list<int>  $months
     * @return list<array{type:string,message:string}>
     */
    private function comparePlanItem(RpdItem $item, array $row, array $months, int $quarter): array
    {
        $details = $this->periodDetails($row, $months, $quarter);
        $issues = [];

        $storedCode = trim((string) $item->account_code);
        $currentCode = trim((string) ($row['account_code'] ?? ''));
        if ($currentCode !== $storedCode) {
            $issues[] = ['type' => 'account_code', 'message' => "Kode rekening berubah: {$storedCode} → {$currentCode}."];
        }

        if (abs($details['unit_price'] - (float) $item->unit_price) > 0.5) {
            $issues[] = ['type' => 'unit_price', 'message' => 'Harga satuan berubah: Rp '.$this->formatRupiah((float) $item->unit_price).' → Rp '.$this->formatRupiah($details['unit_price']).'.'];
        }

        // Volume rencana ARKAS saat item dipilih tidak disimpan
        // tersendiri; diturunkan dari snapshot jumlah rencana
        // dibagi harga satuan saat itu.
        $storedPlanQty = (float) $item->unit_price > 0 ? (float) $item->plan_amount / (float) $item->unit_price : null;
        $qtyChanged = $storedPlanQty !== null && $details['volume'] > 0 && abs($details['volume'] - $storedPlanQty) > 0.01;
        $amountChanged = abs($details['plan'] - (float) $item->plan_amount) > 0.5;
        if ($qtyChanged || $amountChanged) {
            $unit = $details['unit'] !== '' ? $details['unit'] : (string) $item->unit;
            $issues[] = ['type' => 'plan', 'message' => $qtyChanged
                ? 'Rencana ARKAS berubah: kini '.$this->formatQty($details['volume']).' '.$unit.' (Rp '.$this->formatRupiah($details['plan']).'), saat rencana dibuat '.$this->formatQty($storedPlanQty).' '.$unit.' (Rp '.$this->formatRupiah((float) $item->plan_amount).').'
                : 'Jumlah rencana ARKAS berubah: kini Rp '.$this->formatRupiah($details['plan']).', saat rencana dibuat Rp '.$this->formatRupiah((float) $item->plan_amount).'.'];
        }

        if ((float) $item->requested_amount > $details['plan'] + 0.5) {
            $issues[] = ['type' => 'exceeds', 'message' => 'Jumlah rencana item ini (Rp '.$this->formatRupiah((float) $item->requested_amount).') melebihi rencana ARKAS terbaru (Rp '.$this->formatRupiah($details['plan']).').'];
        }

        return $issues;
    }

    /** Normalisasi uraian untuk kunci identitas pos (pola lineIdentityKey). */
    private function normalizeDescription(string $description): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $description)));
    }

    private function formatRupiah(float $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }

    /**
     * Baris anggaran snapshot revisi terakhir untuk sumber dana +
     * tahun: LAST_UPDATE terbaru dan is_delete = 0, tanpa syarat
     * pengesahan (keputusan Wilda 2026-11-29 — koreksi seperti salah
     * nomor rekening masih berjenis belanja yang sama, sehingga
     * aturan lama "hanya membaca revisi yang sudah disahkan" dihapus
     * untuk RPD). Laporan berkala resmi tetap membaca revisi
     * disahkan terakhir.
     *
     * @return Collection<int,array>
     */
    private function budgetRows(int $fundSourceId, int $year)
    {
        $latestId = $this->budgets->latestRevisionId($fundSourceId, $year);
        $snapshot = $this->budgets->snapshot($fundSourceId, $year, $latestId === null ? null : [$latestId]);

        return $snapshot['rows'] ?? collect();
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
     * Jumlah yang sudah dialokasikan baris Rencana Belanja lain
     * per baris rapbs: semua rencana pada dokumen tahun + sumber
     * dana yang sama dengan rentang bulan beririsan — termasuk
     * rencana lain pada dokumen yang sama — kecuali alokasi
     * milik rencana yang sedang diubah ($excludePlanId).
     *
     * @param  list<int>  $months
     * @return array<string,float>
     */
    private function claimedByRapbs(int $fiscalYearId, ?int $fundSourceId, array $months, ?int $excludePlanId): array
    {
        $documents = RpdDocument::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('fund_source_id', $fundSourceId)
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
            ->whereNotNull('rpd_plan_id')
            ->when($excludePlanId !== null, fn ($query) => $query->where('rpd_plan_id', '!=', $excludePlanId))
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
