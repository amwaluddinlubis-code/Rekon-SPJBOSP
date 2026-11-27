<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SpjPeriodicReportPrintService;
use App\UseCases\Spj\SpjPeriodicReportUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Multi-pilih sumber dana Laporan Periode: sekolah dengan dua jenis
 * penerimaan pada tahun yang sama (BOSP Reguler + BOS Kinerja).
 * Pilihan menggabungkan angka lintas sumber dana; tanpa pilihan,
 * konteks aktif yang berlaku.
 */
class PeriodicReportFundSelectionTest extends TestCase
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
        FundSource::query()->create(['id' => 2, 'code' => 'BOSKIN', 'name' => 'BOS Kinerja']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        FiscalYear::query()->create(['id' => 2, 'year' => 2026, 'fund_source' => 'BOSKIN', 'fund_source_id' => 2]);
        $school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-DANA',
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
        foreach ([['ANG-1', 1], ['ANG-2', 2]] as [$anggaranId, $fundId]) {
            $this->seedMirrorRow('arkas_mirror_anggaran', $anggaranId, [
                'ID_ANGGARAN' => $anggaranId, 'TAHUN_ANGGARAN' => 2026, 'ID_REF_SUMBER_DANA' => $fundId,
                'IS_AKTIF' => 1, 'IS_APPROVE' => 1,
                'LAST_UPDATE' => '2026-01-10 08:00:00', 'CREATE_DATE' => '2026-01-05 05:00:00',
            ]);
        }
        // Anggaran dana 1: Barang 100 jt. Dana 2: Jasa 20 jt.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-D1', [
            'ID_RAPBS' => 'R-D1', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Kegiatan Dana 1', 'KODE_REKENING' => '5.1.02.01.01.0024',
            'URAIAN' => 'Belanja bahan habis pakai', 'JUMLAH' => 100000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-D2', [
            'ID_RAPBS' => 'R-D2', 'ID_ANGGARAN' => 'ANG-2', 'KODE_KEGIATAN' => '03.03.15.',
            'NAMA_KEGIATAN' => 'Kegiatan Dana 2', 'KODE_REKENING' => '5.1.02.02.01.0013',
            'URAIAN' => 'Belanja jasa kantor', 'JUMLAH' => 20000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-D1', [
            'ID_RAPBS_PERIODE' => 'PP-D1', 'ID_RAPBS' => 'R-D1', 'ID_PERIODE' => '81', 'JUMLAH' => 100000000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-D2', [
            'ID_RAPBS_PERIODE' => 'PP-D2', 'ID_RAPBS' => 'R-D2', 'ID_PERIODE' => '84', 'JUMLAH' => 20000000,
        ]);
        // Kas dana 1: belanja 50 jt (Mar). Kas dana 2: belanja 7 jt (Apr).
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-B1', [
            'ID_KAS_UMUM' => 'KAS-B1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU01', 'TANGGAL_TRANSAKSI' => '2026-03-07', 'URAIAN' => 'Beli bahan habis pakai',
            'KODE_REKENING' => '5.1.02.01.01.0024', 'JUMLAH' => 50000000, 'ID_REF_SUMBER_DANA' => 1,
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-X1', [
            'ID_KAS_UMUM' => 'KAS-X1', 'KATEGORI_BKU' => 'BELANJA', 'REK_BKU' => 'Kas Keluar',
            'NO_BUKTI' => 'BPU99', 'TANGGAL_TRANSAKSI' => '2026-04-01', 'URAIAN' => 'Belanja jasa dana kinerja',
            'KODE_REKENING' => '5.1.02.02.01.0013', 'JUMLAH' => 7000000, 'ID_REF_SUMBER_DANA' => 2,
        ]);
        // Transaksi SPJ per sumber dana untuk jalur ringkasan use case.
        Transaction::query()->create(['fiscal_year_id' => 1, 'fund_source_id' => 1, 'id_kas_umum' => 'KAS-B1']);
        Transaction::query()->create(['fiscal_year_id' => 2, 'fund_source_id' => 2, 'id_kas_umum' => 'KAS-X1']);
    }

    public function test_fund_options_and_selection_sanitization(): void
    {
        $useCase = app(SpjPeriodicReportUseCase::class);

        $options = $useCase->fundOptions();
        $this->assertSame([1, 2], array_column($options, 'id'));
        $this->assertSame('BOS Kinerja', $options[1]['name']);

        $selection = $useCase->fundSelection([2, 99, 2]);
        $this->assertSame([2], $selection['fundIds']);
        $this->assertSame([2], $selection['fiscalYearIds']);
        $this->assertTrue($selection['explicit']);

        $default = $useCase->fundSelection(null);
        $this->assertSame([1], $default['fundIds']);
        $this->assertFalse($default['explicit']);
    }

    public function test_summary_counts_transactions_across_selected_funds(): void
    {
        $useCase = app(SpjPeriodicReportUseCase::class);

        $this->assertSame(1, $useCase->summary('tahunan', null)['transaction_count']);
        $this->assertSame(1, $useCase->summary('tahunan', null, [1])['transaction_count']);
        $this->assertSame(1, $useCase->summary('tahunan', null, [2])['transaction_count']);
        $this->assertSame(2, $useCase->summary('tahunan', null, [1, 2])['transaction_count']);
        // Pilihan kosong jatuh ke sumber dana aktif.
        $this->assertSame(1, $useCase->summary('tahunan', null, [])['transaction_count']);
    }

    public function test_kertas_kerja_combines_selected_funds(): void
    {
        $service = app(SpjPeriodicReportPrintService::class);

        $default = $service->build('tahunan', 'kertas_kerja', null);
        $byName = collect($default['kertasKerja']['rincian'])->keyBy('name');
        $this->assertSame(100000000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(50000000.0, $byName['JUMLAH BELANJA']['realisasi']);
        $this->assertSame('BOSP Reguler', $default['fundSource']);

        $combined = $service->build('tahunan', 'kertas_kerja', null, [1, 2]);
        $byName = collect($combined['kertasKerja']['rincian'])->keyBy('name');
        $this->assertSame(120000000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(57000000.0, $byName['JUMLAH BELANJA']['realisasi']);
        $this->assertSame('BOSP Reguler + BOS Kinerja', $combined['fundSource']);
        $byCode = collect($combined['kertasKerja']['rincian'])->filter(fn (array $row): bool => $row['code'] !== '')->keyBy('code');
        $this->assertSame(20000000.0, $byCode['5.1.02.02']['anggaran']);
        $this->assertSame(7000000.0, $byCode['5.1.02.02']['realisasi']);

        $kinerjaOnly = $service->build('tahunan', 'kertas_kerja', null, [2]);
        $byName = collect($kinerjaOnly['kertasKerja']['rincian'])->keyBy('name');
        $this->assertSame(20000000.0, $byName['JUMLAH BELANJA']['anggaran']);
        $this->assertSame(7000000.0, $byName['JUMLAH BELANJA']['realisasi']);
    }
}
