<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\User;
use App\Services\SpjPeriodicReportPrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BpkDinasFormatTest extends TestCase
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

        $fund = FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $school = School::query()->create(['npsn' => '10208183', 'school_code' => 'SCH-BPK', 'name' => 'SD Negeri 318 Bangun Saroha', 'address' => 'Jl. Tes', 'district' => 'Ranto Baek', 'regency' => 'Mandailing Natal', 'province' => 'Sumatera Utara']);
        DB::connection('school')->table('school_profiles')->insert([
            'fiscal_year_id' => $year->id,
            'principal_name' => 'Wilda, S.Pd.',
            'principal_nip' => '198111072005022004',
            'treasurer_name' => 'Ali Sakti, S.Pd.',
            'treasurer_nip' => '197012032012121001',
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

        $this->seedQuarterMirror();
    }

    protected function tearDown(): void
    {
        DB::purge('school');

        parent::tearDown();
    }

    private function seedMirrorRow(string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        DB::connection('school')->table('arkas_mirror_kas_umum')->insert([
            'source_key' => $key,
            'payload' => $json,
            'source_hash' => hash('sha256', $json),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedQuarterMirror(): void
    {
        $this->seedMirrorRow('SALDO-B', ['ID_KAS_UMUM' => 'SALDO-B', 'KATEGORI_BKU' => 'SALDO_AWAL', 'REK_BKU' => 'Saldo Awal Bank', 'TANGGAL_TRANSAKSI' => '2026-01-01', 'URAIAN' => 'Saldo Bank Des 2025', 'JUMLAH' => 1000000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('SALDO-T', ['ID_KAS_UMUM' => 'SALDO-T', 'KATEGORI_BKU' => 'SALDO_AWAL', 'REK_BKU' => 'Saldo Awal Tunai', 'TANGGAL_TRANSAKSI' => '2026-01-01', 'URAIAN' => 'Saldo Tunai Des 2025', 'JUMLAH' => 500000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('TRM-1', ['ID_KAS_UMUM' => 'TRM-1', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Terima Dana BOS', 'NO_BUKTI' => 'BBU01', 'TANGGAL_TRANSAKSI' => '2026-02-21', 'URAIAN' => 'Terima Dana BOSP', 'JUMLAH' => 58050000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-1', ['ID_KAS_UMUM' => 'BLJ-1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU01', 'TANGGAL_TRANSAKSI' => '2026-03-06', 'URAIAN' => 'Belanja ATK', 'KODE_REKENING' => '5.1.02.01.01.0024', 'JUMLAH' => 2000000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-2', ['ID_KAS_UMUM' => 'BLJ-2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU02', 'TANGGAL_TRANSAKSI' => '2026-03-06', 'URAIAN' => 'Honor', 'KODE_REKENING' => '5.1.02.02.01.0031', 'JUMLAH' => 4500000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-3', ['ID_KAS_UMUM' => 'BLJ-3', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar Non Tunai', 'NO_BUKTI' => 'BPU03', 'TANGGAL_TRANSAKSI' => '2026-03-07', 'URAIAN' => 'Kursi', 'KODE_REKENING' => '5.2.02.05.02.0001', 'JUMLAH' => 3200000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('SLD-NEXT-B', ['ID_KAS_UMUM' => 'SLD-NEXT-B', 'KATEGORI_BKU' => 'SALDO_AWAL', 'REK_BKU' => 'Saldo Awal Bank', 'TANGGAL_TRANSAKSI' => '2026-04-01', 'URAIAN' => 'Saldo Bank Mar 2026', 'JUMLAH' => 48000000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('SLD-NEXT-T', ['ID_KAS_UMUM' => 'SLD-NEXT-T', 'KATEGORI_BKU' => 'SALDO_AWAL', 'REK_BKU' => 'Saldo Awal Tunai', 'TANGGAL_TRANSAKSI' => '2026-04-01', 'URAIAN' => 'Saldo Tunai Mar 2026', 'JUMLAH' => 800000, 'ID_REF_SUMBER_DANA' => 1]);
    }

    public function test_bpk_dinas_sections_follow_official_arithmetic(): void
    {
        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'bpk_bos', 1);

        $this->assertNotNull($payload);
        $this->assertSame('bpk_bos', $payload['presentation']);

        $data = $payload['bpkData'];
        $this->assertSame(1000000.0, $data['openingBank']);
        $this->assertSame(500000.0, $data['openingCash']);
        $this->assertSame('01-01-2026', $data['openingDate']);
        $this->assertSame(58050000.0, $data['terimaTotal']);
        $this->assertSame(58050000.0, $data['terimaReguler']);
        $this->assertSame(2000000.0, $data['op']['persediaan']);
        $this->assertSame(4500000.0, $data['op']['jasa']);
        $this->assertSame(3200000.0, $data['modal']['B']);
        $this->assertSame(6500000.0, $data['opTotal']);
        $this->assertSame(3200000.0, $data['modalTotal']);
        $this->assertSame(58050000.0, $data['masukTotal']);
        $this->assertSame(9700000.0, $data['keluarTotal']);
        $this->assertSame(49850000.0, $data['closing']);
        $this->assertSame(48000000.0, $data['closingBank']);
        $this->assertSame(800000.0, $data['closingCash']);
        $this->assertSame('REKAP REALISASI PENGGUNAAN DANA BOSP TRIWULAN I TAHUN 2026', $payload['bpkTitle']['title']);
    }

    /**
     * Pola lapangan SDN 309 Manisak TW III 2026 (dibaca dari BKU
     * 2026-12-05): belanja jasa berkode 5.1.02.02.01.0026/0027/0030
     * sebelumnya jatuh ke Persediaan karena hanya 0013/0031 dan sub
     * 02.04 yang diakui sebagai jasa. Seluruh keluarga 5.1.02.02 harus
     * masuk Jasa, kecuali 0063 (telepon) yang masuk seksi Koran.
     */
    public function test_bpk_all_510202_codes_count_as_jasa_except_0063_telepon(): void
    {
        $this->seedMirrorRow('BLJ-J1', ['ID_KAS_UMUM' => 'BLJ-J1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU41', 'TANGGAL_TRANSAKSI' => '2026-03-15', 'URAIAN' => 'Jasa narasumber 0026', 'KODE_REKENING' => '5.1.02.02.01.0026', 'JUMLAH' => 2400000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-J2', ['ID_KAS_UMUM' => 'BLJ-J2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU42', 'TANGGAL_TRANSAKSI' => '2026-03-15', 'URAIAN' => 'Jasa narasumber 0027', 'KODE_REKENING' => '5.1.02.02.01.0027', 'JUMLAH' => 2400000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-J3', ['ID_KAS_UMUM' => 'BLJ-J3', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU43', 'TANGGAL_TRANSAKSI' => '2026-03-16', 'URAIAN' => 'Jasa narasumber 0030', 'KODE_REKENING' => '5.1.02.02.01.0030', 'JUMLAH' => 2250000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-J4', ['ID_KAS_UMUM' => 'BLJ-J4', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU45', 'TANGGAL_TRANSAKSI' => '2026-03-16', 'URAIAN' => 'Sewa kendaraan', 'KODE_REKENING' => '5.1.02.02.04.0036', 'JUMLAH' => 1800000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-T1', ['ID_KAS_UMUM' => 'BLJ-T1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU48', 'TANGGAL_TRANSAKSI' => '2026-03-17', 'URAIAN' => 'Biaya Pulsa / Paket Nelpon Bulanan', 'KODE_REKENING' => '5.1.02.02.01.0063', 'JUMLAH' => 330000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-T2', ['ID_KAS_UMUM' => 'BLJ-T2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BNU50', 'TANGGAL_TRANSAKSI' => '2026-03-17', 'URAIAN' => 'Internet Bandwidht 10 Mbps', 'KODE_REKENING' => '5.1.02.02.01.0063', 'JUMLAH' => 900000, 'ID_REF_SUMBER_DANA' => 1]);

        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'bpk_bos', 1);
        $data = $payload['bpkData'];

        // Jasa = 0031 bawaan 4.500.000 + 0026/0027/0030 7.050.000 + sewa 02.04 1.800.000.
        $this->assertSame(13350000.0, $data['op']['jasa']);
        $this->assertSame(13350000.0, $data['opReguler']['jasa']);
        // Telepon 0063 tetap di seksi Koran, bukan Jasa.
        $this->assertSame(1230000.0, $data['op']['koran']);
        // Persediaan tidak lagi menelan belanja jasa: tetap ATK 0024 saja.
        $this->assertSame(2000000.0, $data['op']['persediaan']);
        $this->assertSame(16580000.0, $data['opTotal']);
        $this->assertSame(19780000.0, $data['keluarTotal']);
    }

    /**
     * Konsumsi BPK memakai pembeda yang sama dengan Laporan BHP:
     * seluruh keluarga makanan/minuman (0052, 0053, 0055, 0056, 0057,
     * 0058) masuk seksi Makan dan Minum — disamakan atas keputusan
     * pengguna 2026-12-05; 0052 + 0055 juga ketetapan grup Konsumsi
     * Kertas Kerja dan RPD. 0054 bukan makanan/minuman, tetap barang.
     */
    public function test_bpk_konsumsi_family_counts_as_makan_except_0054(): void
    {
        $this->seedMirrorRow('BLJ-M1', ['ID_KAS_UMUM' => 'BLJ-M1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU10', 'TANGGAL_TRANSAKSI' => '2026-03-18', 'URAIAN' => 'Makanan dan Minuman Rapat', 'KODE_REKENING' => '5.1.02.01.01.0052', 'JUMLAH' => 500000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M2', ['ID_KAS_UMUM' => 'BLJ-M2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU11', 'TANGGAL_TRANSAKSI' => '2026-03-19', 'URAIAN' => 'Makanan dan Minuman Fasilitas Pelayanan', 'KODE_REKENING' => '5.1.02.01.01.0055', 'JUMLAH' => 750000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M3', ['ID_KAS_UMUM' => 'BLJ-M3', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU12', 'TANGGAL_TRANSAKSI' => '2026-03-20', 'URAIAN' => 'Jamuan Tamu', 'KODE_REKENING' => '5.1.02.01.01.0053', 'JUMLAH' => 300000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M4', ['ID_KAS_UMUM' => 'BLJ-M4', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU13', 'TANGGAL_TRANSAKSI' => '2026-03-20', 'URAIAN' => 'Makanan dan Minuman Urusan Kesehatan', 'KODE_REKENING' => '5.1.02.01.01.0056', 'JUMLAH' => 200000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M5', ['ID_KAS_UMUM' => 'BLJ-M5', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU14', 'TANGGAL_TRANSAKSI' => '2026-03-21', 'URAIAN' => 'Makanan dan Minuman Urusan Sosial', 'KODE_REKENING' => '5.1.02.01.01.0057', 'JUMLAH' => 150000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M6', ['ID_KAS_UMUM' => 'BLJ-M6', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU15', 'TANGGAL_TRANSAKSI' => '2026-03-21', 'URAIAN' => 'Makanan dan Minuman Aktivitas Lapangan', 'KODE_REKENING' => '5.1.02.01.01.0058', 'JUMLAH' => 100000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-M7', ['ID_KAS_UMUM' => 'BLJ-M7', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU16', 'TANGGAL_TRANSAKSI' => '2026-03-22', 'URAIAN' => 'Penambah Daya Tahan Tubuh', 'KODE_REKENING' => '5.1.02.01.01.0054', 'JUMLAH' => 250000, 'ID_REF_SUMBER_DANA' => 1]);

        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'bpk_bos', 1);
        $data = $payload['bpkData'];

        $this->assertSame(2000000.0, $data['op']['makan']);
        $this->assertSame(2000000.0, $data['opReguler']['makan']);
        // Persediaan = ATK 0024 2.000.000 + 0054 250.000 (bukan konsumsi).
        $this->assertSame(2250000.0, $data['op']['persediaan']);
    }

    /**
     * Fixture multi-dana bergaya SDN 316: pencairan Kinerja + Afirmasi,
     * bunga beberapa entri per bulan (termasuk nol dan lintas dana),
     * belanja modal KIB B dari Kinerja dan KIB E dari Afirmasi.
     */
    private function seedMultiFundMirror(): void
    {
        FundSource::query()->create(['id' => 2, 'code' => 'BOSP-KIN', 'name' => 'BOS Kinerja']);
        FundSource::query()->create(['id' => 3, 'code' => 'BOSP-AFI', 'name' => 'BOS Afirmasi']);

        $this->seedMirrorRow('TRM-K', ['ID_KAS_UMUM' => 'TRM-K', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Terima Dana BOS', 'NO_BUKTI' => 'BBU02', 'TANGGAL_TRANSAKSI' => '2026-02-10', 'URAIAN' => 'Terima Dana BOSP Tahap 1 2026', 'JUMLAH' => 10000000, 'ID_REF_SUMBER_DANA' => 2]);
        $this->seedMirrorRow('TRM-A', ['ID_KAS_UMUM' => 'TRM-A', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Terima Dana BOS', 'NO_BUKTI' => 'BBU03', 'TANGGAL_TRANSAKSI' => '2026-03-15', 'URAIAN' => 'Terima Dana BOSP', 'JUMLAH' => 5000000, 'ID_REF_SUMBER_DANA' => 3]);
        $this->seedMirrorRow('BNG-1', ['ID_KAS_UMUM' => 'BNG-1', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Bunga Bank', 'TANGGAL_TRANSAKSI' => '2026-01-31', 'URAIAN' => 'Bunga Bank', 'JUMLAH' => 100000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BNG-2', ['ID_KAS_UMUM' => 'BNG-2', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Bunga Bank', 'TANGGAL_TRANSAKSI' => '2026-01-31', 'URAIAN' => 'Bunga Bank', 'JUMLAH' => 50000, 'ID_REF_SUMBER_DANA' => 2]);
        $this->seedMirrorRow('BNG-3', ['ID_KAS_UMUM' => 'BNG-3', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Bunga Bank', 'TANGGAL_TRANSAKSI' => '2026-01-15', 'URAIAN' => 'Bunga Bank', 'JUMLAH' => 0, 'ID_REF_SUMBER_DANA' => 3]);
        $this->seedMirrorRow('BNG-4', ['ID_KAS_UMUM' => 'BNG-4', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Bunga Bank', 'TANGGAL_TRANSAKSI' => '2026-02-28', 'URAIAN' => 'Bunga Bank', 'JUMLAH' => 165698, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('BLJ-K1', ['ID_KAS_UMUM' => 'BLJ-K1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar Non Tunai', 'NO_BUKTI' => 'BPU04', 'TANGGAL_TRANSAKSI' => '2026-03-10', 'URAIAN' => 'Laptop', 'KODE_REKENING' => '5.2.02.05.02.0001', 'JUMLAH' => 5000000, 'ID_REF_SUMBER_DANA' => 2]);
        $this->seedMirrorRow('BLJ-A1', ['ID_KAS_UMUM' => 'BLJ-A1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar Non Tunai', 'NO_BUKTI' => 'BPU05', 'TANGGAL_TRANSAKSI' => '2026-03-12', 'URAIAN' => 'Buku', 'KODE_REKENING' => '5.2.05.01.01.0001', 'JUMLAH' => 25000000, 'ID_REF_SUMBER_DANA' => 3]);
        $this->seedMirrorRow('BLJ-A2', ['ID_KAS_UMUM' => 'BLJ-A2', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar', 'NO_BUKTI' => 'BPU06', 'TANGGAL_TRANSAKSI' => '2026-03-13', 'URAIAN' => 'ATK Afirmasi', 'KODE_REKENING' => '5.1.02.01.01.0024', 'JUMLAH' => 1000000, 'ID_REF_SUMBER_DANA' => 3]);
    }

    public function test_bpk_fund_breakdowns_sum_to_totals_and_labels_follow_official_format(): void
    {
        $this->seedMultiFundMirror();

        $payload = app(SpjPeriodicReportPrintService::class)->build('triwulan', 'bpk_bos', 1);
        $this->assertNotNull($payload);
        $data = $payload['bpkData'];

        // Pencairan terpisah per dana dan menjumlah ke total.
        $this->assertSame(73050000.0, $data['terimaTotal']);
        $this->assertSame(58050000.0, $data['terimaReguler']);
        $this->assertSame(10000000.0, $data['terimaKinerja']);
        $this->assertSame(5000000.0, $data['terimaAfirmasi']);
        $this->assertSame(
            $data['terimaTotal'],
            $data['terimaReguler'] + $data['terimaKinerja'] + $data['terimaAfirmasi']
        );

        // Label pencairan resmi: semester untuk Reguler, nama dana untuk
        // Kinerja/Afirmasi; tanggal DD-MM-YYYY (bukan teks BKU mentah).
        $this->assertSame(
            [
                ['label' => 'SEMESTER I', 'date' => '21-02-2026', 'amount' => 58050000.0],
                ['label' => 'BOSP Kinerja', 'date' => '10-02-2026', 'amount' => 10000000.0],
                ['label' => 'BOSP Afirmasi', 'date' => '15-03-2026', 'amount' => 5000000.0],
            ],
            $data['terimaRows']
        );

        // Bunga diagregat satu baris per bulan walau banyak entri/dana.
        $this->assertSame(315698.0, $data['bungaTotal']);
        $this->assertSame(315698.0, $data['bebanBunga']);
        $this->assertSame(
            [
                ['label' => 'Bulan Januari 2026', 'endDate' => '31-01-2026', 'amount' => 150000.0],
                ['label' => 'Bulan Februari 2026', 'endDate' => '28-02-2026', 'amount' => 165698.0],
                ['label' => 'Bulan Maret 2026', 'endDate' => '31-03-2026', 'amount' => 0.0],
            ],
            $data['bungaRows']
        );

        // Rincian belanja per dana menjumlah ke total kategori.
        $this->assertSame(8200000.0, $data['modal']['B']);
        $this->assertSame(3200000.0, $data['modalByFund']['reguler']['B']);
        $this->assertSame(5000000.0, $data['modalByFund']['kinerja']['B']);
        $this->assertSame(0.0, $data['modalByFund']['afirmasi']['B']);
        $this->assertSame(25000000.0, $data['modal']['E']);
        $this->assertSame(25000000.0, $data['modalByFund']['afirmasi']['E']);
        $this->assertSame(3000000.0, $data['op']['persediaan']);
        $this->assertSame(1000000.0, $data['opByFund']['afirmasi']['persediaan']);
        foreach (['persediaan', 'perjalanan', 'pemeliharaan', 'koran', 'makan', 'jasa'] as $key) {
            $this->assertSame(
                $data['op'][$key],
                $data['opByFund']['reguler'][$key] + $data['opByFund']['kinerja'][$key] + $data['opByFund']['afirmasi'][$key],
                'Rincian dana belanja operasional '.$key.' harus menjumlah ke total.'
            );
        }

        // Saldo awal per dana + label/tanggal resmi.
        $this->assertSame(1000000.0, $data['openingBankByFund']['reguler']);
        $this->assertSame(0.0, $data['openingBankByFund']['kinerja']);
        $this->assertSame(0.0, $data['openingBankByFund']['afirmasi']);
        $this->assertSame('SALDO AWAL 01 JANUARI (Saldo Bank + Saldo Kas Tunai)', $data['openingLabel']);
        $this->assertSame('31-03-2026', $data['finalDate']);
        $this->assertSame('SALDO AKHIR 31 MARET 2026 (TOTAL)', $data['closingLabel']);
    }

    public function test_bpk_interest_aggregation_and_dates_follow_scope(): void
    {
        $this->seedMultiFundMirror();

        $semester = app(SpjPeriodicReportPrintService::class)->build('semester', 'bpk_bos', 1);
        $this->assertNotNull($semester);
        $this->assertSame(
            [
                ['label' => 'Triwulan I', 'endDate' => '31-03-2026', 'amount' => 315698.0],
                ['label' => 'Triwulan II', 'endDate' => '30-06-2026', 'amount' => 0.0],
            ],
            $semester['bpkData']['bungaRows']
        );
        $this->assertSame('30-06-2026', $semester['bpkData']['finalDate']);
        $this->assertSame('REKAP REALISASI PENGGUNAAN DANA BOSP SEMESTER I TAHUN 2026', $semester['bpkTitle']['title']);

        $annual = app(SpjPeriodicReportPrintService::class)->build('tahunan', 'bpk_bos', null);
        $this->assertNotNull($annual);
        $this->assertSame(
            [
                ['label' => 'Semester I', 'endDate' => '30-06-2026', 'amount' => 315698.0],
                ['label' => 'Semester II', 'endDate' => '31-12-2026', 'amount' => 0.0],
            ],
            $annual['bpkData']['bungaRows']
        );
        $this->assertSame('31-12-2026', $annual['bpkData']['finalDate']);
        $this->assertSame('SALDO AKHIR 31 DESEMBER 2026 (TOTAL)', $annual['bpkData']['closingLabel']);
        // Tanpa baris Saldo Awal Januari 2027, saldo akhir seluruhnya di bank.
        $this->assertSame($annual['bpkData']['closing'], $annual['bpkData']['closingBank']);
        $this->assertSame(0.0, $annual['bpkData']['closingCash']);

        // Periode sisa merender dengan tanggal akhir periode masing-masing.
        $service = app(SpjPeriodicReportPrintService::class);
        $this->assertSame('30-09-2026', $service->build('triwulan', 'bpk_bos', 3)['bpkData']['finalDate']);
        $this->assertSame('31-12-2026', $service->build('triwulan', 'bpk_bos', 4)['bpkData']['finalDate']);
        $semesterDua = $service->build('semester', 'bpk_bos', 2);
        $this->assertSame('31-12-2026', $semesterDua['bpkData']['finalDate']);
        $this->assertSame(
            ['Triwulan III', 'Triwulan IV'],
            array_column($semesterDua['bpkData']['bungaRows'], 'label')
        );
        $this->assertSame('REKAP REALISASI PENGGUNAAN DANA BOSP SEMESTER II TAHUN 2026', $semesterDua['bpkTitle']['title']);
    }

    public function test_bpk_opening_balance_chains_from_previous_quarter_closing(): void
    {
        $service = app(SpjPeriodicReportPrintService::class);

        $first = $service->build('triwulan', 'bpk_bos', 1);
        $second = $service->build('triwulan', 'bpk_bos', 2);
        $this->assertNotNull($first);
        $this->assertNotNull($second);

        $this->assertSame($first['bpkData']['closingBank'], $second['bpkData']['openingBank']);
        $this->assertSame($first['bpkData']['closingCash'], $second['bpkData']['openingCash']);
        $this->assertSame(48000000.0, $second['bpkData']['openingBank']);
        $this->assertSame('SALDO AWAL 01 APRIL (Saldo Bank + Saldo Kas Tunai)', $second['bpkData']['openingLabel']);
        $this->assertSame('30-06-2026', $second['bpkData']['finalDate']);
    }

    public function test_bpk_print_renders_afirmasi_rows_and_official_labels(): void
    {
        $this->seedMultiFundMirror();

        $response = $this->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1');
        $response->assertOk();
        $html = (string) $response->getContent();

        $response->assertSee('REKAP REALISASI PENGGUNAAN DANA BOSP TRIWULAN I TAHUN 2026', false);
        $response->assertSee('BOSP Afirmasi', false);
        $response->assertSee('SEMESTER I', false);
        $response->assertSee('21-02-2026', false);
        $response->assertSee('SALDO AKHIR 31 MARET 2026 (TOTAL)', false);
        $response->assertSee('Bendahara BOSP', false);
        $response->assertDontSee('Terima Dana BOSP Tahap 1 2026', false);
        $response->assertDontSee('Bos Reguler', false);
        // Satu baris bunga per bulan di pendapatan + satu di beban bunga.
        $this->assertSame(2, substr_count($html, 'Bulan Januari 2026'));
        $this->assertSame(2, substr_count($html, 'Bulan Februari 2026'));
    }

    public function test_bpk_print_route_renders_dinas_layout(): void
    {
        $response = $this->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1');

        $response->assertOk();
        $response->assertSee('DINAS PENDIDIKAN DAN KEBUDAYAAN', false);
        $response->assertSee('DATA REALISASI KEUANGAN', false);
        $response->assertSee('Belanja Persediaan Barang Pakai Habis', false);
        $response->assertSee('KIB B (PERALATAN DAN MESIN)', false);
        $response->assertSee('Dibuat Oleh', false);
        $response->assertSee('pengembalian sisa uang', false);
        // Partial BPK membawa bloknya sendiri; blok generik tidak boleh ganda.
        $this->assertSame(1, substr_count((string) $response->getContent(), '<table class="signature-table'));
        // Kolom NO (1) dan TANGGAL (3) tabel realisasi rata tengah.
        $response->assertSee('.report-table.bpk-dinas-table tbody td:nth-child(1)', false);
        $response->assertSee('.report-table.bpk-dinas-table tbody td:nth-child(3)', false);
    }

    public function test_bpk_column_widths_use_configurable_array(): void
    {
        $default = (string) $this->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1')->getContent();
        $configured = (array) config('spj.periodic_report_column_widths.bpk_bos.table');
        $configuredMeta = (array) config('spj.periodic_report_column_widths.bpk_bos.meta');

        $this->assertStringContainsString('<col style="width: '.$configured[0].'">', $default);
        $this->assertStringContainsString('<col style="width: '.$configured[1].'">', $default);

        config()->set('spj.periodic_report_column_widths.bpk_bos', [
            'table' => ['5%', '45%', '10%', '13.34%', '13.33%', '13.33%'],
        ]);

        $custom = (string) $this->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1')->getContent();

        $this->assertStringContainsString('<col style="width: 5%">', $custom);
        $this->assertStringContainsString('<col style="width: 45%">', $custom);
        $this->assertStringContainsString('<col style="width: 13.34%">', $custom);
        $this->assertStringNotContainsString('<col style="width: '.$configured[0].'">', $custom);
        // Kunci yang tidak dikirim tetap memakai default partial.
        $this->assertStringContainsString('<col style="width: '.$configuredMeta[1].'">', $custom);
    }
}
