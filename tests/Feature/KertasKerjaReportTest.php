<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\User;
use App\Services\SpjPeriodicReportPrintService;
use App\Services\SpjPeriodicReportRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lembar Kertas Kerja (scope tahunan): rincian anggaran vs realisasi
 * per kode rekening + rencana pelaksanaan anggaran per Tahap.
 * Angka fixture meniru kertas kerja SDN 316 Ranto Panjang TA 2026
 * (diperkecil): pagu 179.363.000 = Barang 100.000.000 + Pemeliharaan
 * 30.265.000 + Modal Aset Tetap Lainnya 49.098.000.
 */
class KertasKerjaReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.school.database', ':memory:');
        config()->set('database.connections.school.journal_mode', null);
        DB::purge('school');

        Artisan::call('migrate', [
            '--database' => 'school',
            '--path' => 'database/migrations/school',
            '--force' => true,
        ]);

        $fund = FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-KK',
            'name' => 'SD NEGERI 316 RANTO PANJANG',
            'address' => 'Ranto Panjang',
            'desa' => 'Ranto Panjang',
            'district' => 'Ranto Baek',
            'regency' => 'Kab. Mandailing Natal',
            'province' => 'Prov. Sumatera Utara',
        ]);
        DB::connection('school')->table('school_profiles')->insert([
            'fiscal_year_id' => $year->id,
            'principal_name' => 'Ubaidah Nasution, S.Pd.',
            'principal_nip' => '197002012000032007',
            'treasurer_name' => 'Tarmini, S.Pd.',
            'treasurer_nip' => '198603312022212019',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]));
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $year->id,
            'active_fund_source_id' => $fund->id,
        ]);

        $this->seedData();
    }

    protected function tearDown(): void
    {
        DB::purge('school');

        parent::tearDown();
    }

    private function seedMirrorRow(string $table, string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        DB::connection('school')->table($table)->insert([
            'source_key' => $key,
            'payload' => $json,
            'source_hash' => hash('sha256', $json),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedData(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-1', [
            'ID_ANGGARAN' => 'ANG-1', 'TAHUN_ANGGARAN' => 2026, 'ID_REF_SUMBER_DANA' => 1,
            'IS_AKTIF' => 1, 'IS_APPROVE' => 1,
            'LAST_UPDATE' => '2026-01-10 08:00:00', 'CREATE_DATE' => '2026-01-05 05:00:00',
        ]);
        // Anggaran: Barang 100 jt (pecahan Jan 60 jt + Sep 40 jt),
        // Pemeliharaan 30.265.000 (Mar), Modal 49.098.000 (Okt).
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-1', [
            'ID_RAPBS' => 'R-KK-1', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Kegiatan Uji', 'KODE_REKENING' => '5.1.02.01.01.0024',
            'URAIAN' => 'Belanja bahan habis pakai', 'JUMLAH' => 100000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-2', [
            'ID_RAPBS' => 'R-KK-2', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '05.05.01.',
            'NAMA_KEGIATAN' => 'Pemeliharaan Uji', 'KODE_REKENING' => '5.1.02.03.02.0001',
            'URAIAN' => 'Pemeliharaan gedung', 'JUMLAH' => 30265000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-3', [
            'ID_RAPBS' => 'R-KK-3', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '05.02.05.',
            'NAMA_KEGIATAN' => 'Pengadaan Buku', 'KODE_REKENING' => '5.2.05.01.01.0004',
            'URAIAN' => 'Buku pengayaan', 'JUMLAH' => 49098000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-KK-1A', [
            'ID_RAPBS_PERIODE' => 'PP-KK-1A', 'ID_RAPBS' => 'R-KK-1', 'ID_PERIODE' => '81', 'JUMLAH' => 60000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-KK-1B', [
            'ID_RAPBS_PERIODE' => 'PP-KK-1B', 'ID_RAPBS' => 'R-KK-1', 'ID_PERIODE' => '89', 'JUMLAH' => 40000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-KK-2', [
            'ID_RAPBS_PERIODE' => 'PP-KK-2', 'ID_RAPBS' => 'R-KK-2', 'ID_PERIODE' => '83', 'JUMLAH' => 30265000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-KK-3', [
            'ID_RAPBS_PERIODE' => 'PP-KK-3', 'ID_RAPBS' => 'R-KK-3', 'ID_PERIODE' => '90', 'JUMLAH' => 49098000,
        ]);

        // Penerimaan: Tahap I + Tahap II masing-masing 89.681.500;
        // baris ganda (revisi ARKAS) tidak boleh terhitung dua kali.
        $terima = [
            'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Terima Dana BOS', 'ID_REF_SUMBER_DANA' => 1,
        ];
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-T1', $terima + [
            'ID_KAS_UMUM' => 'KAS-T1', 'NO_BUKTI' => 'TDB-1', 'TANGGAL_TRANSAKSI' => '2026-02-01', 'JUMLAH' => 89681500,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-T1B', $terima + [
            'ID_KAS_UMUM' => 'KAS-T1B', 'NO_BUKTI' => 'TDB-1', 'TANGGAL_TRANSAKSI' => '2026-02-01', 'JUMLAH' => 89681500,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-T2', $terima + [
            'ID_KAS_UMUM' => 'KAS-T2', 'NO_BUKTI' => 'TDB-2', 'TANGGAL_TRANSAKSI' => '2026-08-03', 'JUMLAH' => 89681500,
        ]);
        // Realisasi belanja: Barang 50 jt (Mar, Tahap I) + anak pajaknya
        // 5 jt (wajib dikeluarkan) + Modal 49.098.000 (Okt, Tahap II).
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-B1', [
            'ID_KAS_UMUM' => 'KAS-B1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU01', 'TANGGAL_TRANSAKSI' => '2026-03-07', 'URAIAN' => 'Beli bahan habis pakai',
            'KODE_REKENING' => '5.1.02.01.01.0024', 'JUMLAH' => 50000000, 'ID_REF_SUMBER_DANA' => 1,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-B1P', [
            'ID_KAS_UMUM' => 'KAS-B1P', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU01', 'TANGGAL_TRANSAKSI' => '2026-03-07', 'URAIAN' => 'PPN',
            'KODE_REKENING' => '5.1.02.01.01.0024', 'JUMLAH' => 5000000, 'ID_REF_SUMBER_DANA' => 1,
            'PARENT_ID_KAS_UMUM' => 'KAS-B1', 'IS_PPN' => 1,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-B2', [
            'ID_KAS_UMUM' => 'KAS-B2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU02', 'TANGGAL_TRANSAKSI' => '2026-10-12', 'URAIAN' => 'Beli buku pengayaan',
            'KODE_REKENING' => '5.2.05.01.01.0004', 'JUMLAH' => 49098000, 'ID_REF_SUMBER_DANA' => 1,
        ]);
        // Sumber dana lain (id 2): tidak boleh ikut terhitung.
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-X1', [
            'ID_KAS_UMUM' => 'KAS-X1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU99', 'TANGGAL_TRANSAKSI' => '2026-04-01', 'URAIAN' => 'Belanja dana lain',
            'KODE_REKENING' => '5.1.02.02.01.0013', 'JUMLAH' => 7000000, 'ID_REF_SUMBER_DANA' => 2,
        ]);
    }

    public function test_registry_scopes(): void
    {
        $registry = app(SpjPeriodicReportRegistry::class);

        $this->assertNotNull($registry->find('tahunan', 'kertas_kerja'));
        $this->assertNotNull($registry->find('semester', 'kertas_kerja'));
        $this->assertNotNull($registry->find('triwulan', 'kertas_kerja'));
        $this->assertNull($registry->find('bulan', 'kertas_kerja'));
    }

    public function test_kertas_kerja_semester_one_scopes_budget_and_realization(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('semester', 'kertas_kerja', 1);

        $this->assertNotNull($payload);
        $data = $payload['kertasKerja'];
        $this->assertSame('SEMESTER : I TAHUN : 2026', $data['periodLine']);
        $this->assertSame(['Triwulan I', 'Triwulan II'], $data['emberLabel']);
        $this->assertSame('30 Juni 2026', $data['signedDate']);

        $byName = collect($data['rincian'])->keyBy('name');
        // Anggaran semester = pecahan periode di bulan 1-6 saja:
        // Barang Jan 60 jt (Sep 40 jt di luar cakupan) + Pemeliharaan Mar.
        $this->assertSame(90265000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(50000000.0, $byName['JUMLAH BELANJA']['realisasi']);
        $this->assertSame(89681500.0, $byName['JUMLAH PENDAPATAN']['realisasi']);

        $tahap = collect($data['tahap'])->keyBy('name');
        $this->assertSame([90265000.0, 0.0], $tahap['Belanja Operasi']['anggaran']);
        $this->assertSame([50000000.0, 0.0], $tahap['Belanja Operasi']['realisasi']);
        $this->assertSame([89681500.0, 0.0], $tahap['Pendapatan']['realisasi']);
    }

    public function test_kertas_kerja_quarter_one_buckets_by_month(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'kertas_kerja', 1);
        $data = $payload['kertasKerja'];

        $this->assertSame('TRIWULAN : I TAHUN : 2026', $data['periodLine']);
        $this->assertSame(['Januari', 'Februari', 'Maret'], $data['emberLabel']);
        $this->assertSame('31 Maret 2026', $data['signedDate']);

        $tahap = collect($data['tahap'])->keyBy('name');
        $this->assertSame([60000000.0, 0.0, 30265000.0], $tahap['Belanja Operasi']['anggaran']);
        $this->assertSame([0.0, 0.0, 50000000.0], $tahap['Belanja Operasi']['realisasi']);
        $this->assertSame([0.0, 89681500.0, 0.0], $tahap['Pendapatan']['realisasi']);
    }

    public function test_kertas_kerja_quarter_four_modal(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'kertas_kerja', 4);
        $byName = collect($payload['kertasKerja']['rincian'])->keyBy('name');

        $this->assertSame(49098000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(49098000.0, $byName['JUMLAH BELANJA']['realisasi']);
    }

    public function test_sub_classification_under_barang_and_jasa(): void
    {
        // Rekening rincian tambahan: honor (jasa), konsumsi (barang),
        // dan jasa operator yang tidak cocok kelompok mana pun.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-4', [
            'ID_RAPBS' => 'R-KK-4', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.02.01.0003', 'NAMA_REKENING' => 'Belanja Honorarium Narasumber',
            'URAIAN' => 'Honor narasumber', 'JUMLAH' => 10000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-5', [
            'ID_RAPBS' => 'R-KK-5', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.01.01.0052', 'NAMA_REKENING' => 'Belanja Makanan dan Minuman Rapat',
            'URAIAN' => 'Konsumsi rapat', 'JUMLAH' => 5000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-6', [
            'ID_RAPBS' => 'R-KK-6', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.02.01.0013', 'NAMA_REKENING' => 'Belanja Jasa Operator',
            'URAIAN' => 'Jasa operator', 'JUMLAH' => 7000000,
        ]);
        // Kode konsumsi kedua (0055) dengan nama tanpa kata kunci:
        // harus tetap masuk Konsumsi dari kodenya.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-7', [
            'ID_RAPBS' => 'R-KK-7', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.01.01.0055', 'NAMA_REKENING' => 'Belanja Mamin Kegiatan',
            'URAIAN' => 'Mamin kegiatan', 'JUMLAH' => 3000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-KK-7', [
            'ID_KAS_UMUM' => 'K-KK-7', 'KATEGORI_BKU' => 'BELANJA', 'NO_BUKTI' => 'BPU07',
            'TANGGAL_TRANSAKSI' => '2026-04-10', 'URAIAN' => 'Bayar honor narasumber',
            'KODE_REKENING' => '5.1.02.02.01.0003', 'JUMLAH' => 4000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-KK-8', [
            'ID_KAS_UMUM' => 'K-KK-8', 'KATEGORI_BKU' => 'BELANJA', 'NO_BUKTI' => 'BPU08',
            'TANGGAL_TRANSAKSI' => '2026-04-11', 'URAIAN' => 'Beli konsumsi rapat',
            'KODE_REKENING' => '5.1.02.01.01.0052', 'JUMLAH' => 2000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-KK-9', [
            'ID_KAS_UMUM' => 'K-KK-9', 'KATEGORI_BKU' => 'BELANJA', 'NO_BUKTI' => 'BPU09',
            'TANGGAL_TRANSAKSI' => '2026-04-12', 'URAIAN' => 'Beli mamin kegiatan',
            'KODE_REKENING' => '5.1.02.01.01.0055', 'JUMLAH' => 1000000,
        ]);

        $payload = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'kertas_kerja', null);
        $rincian = collect($payload['kertasKerja']['rincian']);
        $byName = $rincian->keyBy('name');
        // Barang: BHP dari awalan kelompok 5.1.02.01.01 (nama daun
        // generik), Konsumsi dari kata kunci nama rekening.
        $this->assertSame(100000000.0, $byName['Belanja Barang Habis Pakai']['anggaran']);
        $this->assertSame(50000000.0, $byName['Belanja Barang Habis Pakai']['realisasi']);
        $this->assertSame(8000000.0, $byName['Belanja Konsumsi / Makan Minum']['anggaran']);
        $this->assertSame(3000000.0, $byName['Belanja Konsumsi / Makan Minum']['realisasi']);
        // Jasa: Honor cocok kata kunci; Jasa Operator masuk Lainnya.
        $this->assertSame(10000000.0, $byName['Belanja Honor']['anggaran']);
        $this->assertSame(4000000.0, $byName['Belanja Honor']['realisasi']);
        $this->assertSame(7000000.0, $byName['Belanja Jasa Lainnya']['anggaran']);

        // Jumlah sub selalu sama dengan induknya.
        $parentBarang = $byName['BELANJA BARANG'];
        $subBarang = $rincian->filter(fn (array $row): bool => ($row['sub'] ?? false) && in_array($row['name'], ['Belanja Barang Habis Pakai', 'Belanja Konsumsi / Makan Minum', 'Belanja Barang Lainnya'], true));
        $this->assertSame($parentBarang['anggaran'], $subBarang->sum('anggaran'));
        $this->assertSame($parentBarang['realisasi'], $subBarang->sum('realisasi'));

        // Sub tampil tepat sesudah baris induknya.
        $names = $rincian->pluck('name')->all();
        $pos = array_search('BELANJA BARANG', $names, true);
        $this->assertSame('Belanja Barang Habis Pakai', $names[$pos + 1]);
        $this->assertSame('Belanja Konsumsi / Makan Minum', $names[$pos + 2]);
    }

    public function test_sub_rules_come_from_account_hierarchies_when_present(): void
    {
        // Definisi di database menggantikan aturan bawaan: Konsumsi
        // hanya dari kata kunci "mamin" dan berganti nama tampil.
        $definitions = [
            ['account_code' => '5.1.02.01#bhp', 'account_name' => 'Belanja Barang Habis Pakai', 'level' => 5, 'group_key' => 'bhp', 'parent_code' => '5.1.02.01', 'match_keywords' => 'habis pakai,pakai habis', 'match_codes' => '5.1.02.01.01', 'sort_order' => 1, 'check_order' => 2],
            ['account_code' => '5.1.02.01#konsumsi', 'account_name' => 'Belanja Konsumsi Kegiatan', 'level' => 5, 'group_key' => 'konsumsi', 'parent_code' => '5.1.02.01', 'match_keywords' => 'mamin', 'match_codes' => '', 'sort_order' => 2, 'check_order' => 1],
            ['account_code' => '5.1.02.01#lainnya_barang', 'account_name' => 'Belanja Barang Lainnya', 'level' => 5, 'group_key' => 'lainnya_barang', 'parent_code' => '5.1.02.01', 'match_keywords' => '', 'match_codes' => '', 'sort_order' => 99, 'check_order' => 99],
        ];
        foreach ($definitions as $definition) {
            DB::connection('school')->table('account_hierarchies')->insert($definition + ['created_at' => now(), 'updated_at' => now()]);
        }
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-5', [
            'ID_RAPBS' => 'R-KK-5', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.01.01.0052', 'NAMA_REKENING' => 'Belanja Makanan dan Minuman Rapat',
            'URAIAN' => 'Konsumsi rapat', 'JUMLAH' => 5000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KK-7', [
            'ID_RAPBS' => 'R-KK-7', 'ID_ANGGARAN' => 'ANG-1', 'ID_REF_SUMBER_DANA' => 1,
            'KODE_REKENING' => '5.1.02.01.01.0055', 'NAMA_REKENING' => 'Belanja Mamin Kegiatan',
            'URAIAN' => 'Mamin kegiatan', 'JUMLAH' => 3000000,
        ]);

        $payload = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'kertas_kerja', null);
        $byName = collect($payload['kertasKerja']['rincian'])->keyBy('name');

        // Nama tampil mengikuti database; 0055 masuk Konsumsi dari
        // kata kunci "mamin", sedangkan 0052 (tanpa kata kunci itu
        // dan tanpa kode cocok pada definisi ini) jatuh ke BHP.
        $this->assertSame(3000000.0, $byName['Belanja Konsumsi Kegiatan']['anggaran']);
        $this->assertSame(105000000.0, $byName['Belanja Barang Habis Pakai']['anggaran']);
        $this->assertArrayNotHasKey('Belanja Konsumsi / Makan Minum', $byName->all());
    }

    public function test_kertas_kerja_rincian_matches_budget_and_realization(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'kertas_kerja', null);

        $this->assertNotNull($payload);
        $this->assertSame('kertas_kerja', $payload['presentation']);
        $this->assertSame('a4', $payload['paper']);
        $this->assertSame('portrait', $payload['orientation']);

        $data = $payload['kertasKerja'];
        $this->assertSame('PEMERINTAH KAB. MANDAILING NATAL', $data['pemerintah']);
        $this->assertSame('10208246 - SD NEGERI 316 RANTO PANJANG', $data['organisasi']);

        $byName = collect($data['rincian'])->keyBy('name');
        $this->assertSame(179363000.0, $byName['JUMLAH PENDAPATAN']['anggaran']);
        $this->assertSame(179363000.0, $byName['JUMLAH PENDAPATAN']['realisasi']);
        $this->assertSame(179363000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(99098000.0, $byName['JUMLAH BELANJA']['realisasi']);
        $this->assertSame(80265000.0, $byName['SURPLUS / (DEFISIT)']['realisasi']);

        $byCode = collect($data['rincian'])->filter(fn (array $row): bool => $row['code'] !== '')->keyBy('code');
        // Kode daun 5.1.02.01.01.0024 digulung ke simpul 4 segmen.
        $this->assertSame(100000000.0, $byCode['5.1.02.01']['anggaran']);
        $this->assertSame(50000000.0, $byCode['5.1.02.01']['realisasi']);
        $this->assertSame('50,0%', $byCode['5.1.02.01']['persen']);
        $this->assertSame('BELANJA PEMELIHARAAN', $byCode['5.1.02.03']['name']);
        $this->assertSame(30265000.0, $byCode['5.1.02.03']['anggaran']);
        $this->assertSame(0.0, $byCode['5.1.02.03']['realisasi']);
        $this->assertSame(49098000.0, $byCode['5.2.05']['anggaran']);
        $this->assertSame('100,0%', $byCode['5.2.05']['persen']);
        // Rekening sumber dana lain tidak bocor ke rincian.
        $this->assertArrayNotHasKey('5.1.02.02', $byCode->all());
    }

    public function test_kertas_kerja_tahap_split(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'kertas_kerja', null);
        $tahap = collect($payload['kertasKerja']['tahap'])->keyBy('name');

        // Anggaran pendapatan per tahap = total belanja per tahap (berimbang).
        $this->assertSame([90265000.0, 89098000.0], $tahap['Pendapatan']['anggaran']);
        $this->assertSame([89681500.0, 89681500.0], $tahap['Pendapatan']['realisasi']);
        $this->assertSame([90265000.0, 40000000.0], $tahap['Belanja Operasi']['anggaran']);
        $this->assertSame([50000000.0, 0.0], $tahap['Belanja Operasi']['realisasi']);
        $this->assertSame([0.0, 49098000.0], $tahap['Belanja Modal']['anggaran']);
        $this->assertSame([0.0, 49098000.0], $tahap['Belanja Modal']['realisasi']);
        $this->assertSame([0.0, 0.0], $tahap['Penerimaan Pembiayaan']['anggaran']);
    }

    public function test_kertas_kerja_rows_for_excel(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'kertas_kerja', null);

        $this->assertSame('Kode Rekening', $payload['columns'][0]['label']);
        $node = collect($payload['rows'])->firstWhere('code', '5.1.02.01');
        $this->assertSame(100000000.0, $node['anggaran']);
        $this->assertSame(50000000.0, $node['sisa']);
    }
}
