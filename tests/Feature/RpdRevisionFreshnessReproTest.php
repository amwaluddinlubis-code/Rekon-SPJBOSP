<?php

namespace Tests\Feature;

use App\Models\ArkasSource;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\User;
use App\Services\ArkasBridgeClient;
use App\Services\ArkasSynchronizationServiceV2;
use App\Services\RpdDisbursementService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Reproduksi laporan Wilda (2026-11-29): qty item diubah di ARKAS
 * (6 -> 4) dan sudah sinkron, tetapi pemilih item RPD Pencairan
 * masih membaca qty lama.
 *
 * Aturan pemilihan revisi sesudah keputusan Wilda (2026-11-29):
 * revisi terakhir menurut LAST_UPDATE dengan is_delete = 0, tanpa
 * syarat pengesahan; sinkron kanonis kini ikut me-mirror baris
 * anggaran.
 */
class RpdRevisionFreshnessReproTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(storage_path('framework/testing/rpd-freshness'));
        config()->set('spj.databases_root', storage_path('framework/testing/rpd-freshness/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-RPD-FRESH',
            'name' => 'SD Negeri 316 Ranto Panjang',
            'address' => 'Ranto Panjang',
            'desa' => 'Ranto Panjang',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]));
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $year->id,
            'active_fund_source_id' => 1,
        ]);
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

    /** Revisi lama ANG-1: raket volume 6 pada TW3 (periode 87 = Juli). */
    private function seedOldRevision(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-1', [
            'id_anggaran' => 'ANG-1', 'tahun_anggaran' => 2026, 'id_ref_sumber_dana' => 1,
            'is_aktif' => 1, 'is_approve' => 1, 'is_revisi' => 0,
            'tanggal_pengajuan' => '2026-04-26 19:57:54', 'tanggal_pengesahan' => '2026-05-06T08:20:51+00:00',
            'last_update' => '2026-05-06T08:20:51+00:00', 'create_date' => '2026-04-16 09:31:51',
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-RAKET-1', [
            'id_rapbs' => 'R-RAKET-1', 'id_anggaran' => 'ANG-1', 'kode_kegiatan' => '06.05.08.',
            'nama_kegiatan' => 'Pembelian Bahan Habis Pakai', 'kode_rekening' => '5.1.02.01.01.0005',
            'uraian' => 'Raket Badminton', 'jumlah' => 1050000,
            'volume_total' => 6, 'satuan' => 'buah', 'harga_satuan' => 175000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-RAKET-1', [
            'id_rapbs_periode' => 'PP-RAKET-1', 'id_rapbs' => 'R-RAKET-1',
            'id_periode' => '87', 'jumlah' => 1050000,
            'volume' => 6, 'satuan' => 'buah', 'harga_satuan' => 175000, 'soft_delete' => 0,
        ]);
    }

    /** Baris rapbs+periode revisi baru ANG-2: raket volume 4. */
    private function seedNewRevisionRows(): void
    {
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-RAKET-2', [
            'id_rapbs' => 'R-RAKET-2', 'id_anggaran' => 'ANG-2', 'kode_kegiatan' => '06.05.08.',
            'nama_kegiatan' => 'Pembelian Bahan Habis Pakai', 'kode_rekening' => '5.1.02.01.01.0005',
            'uraian' => 'Raket Badminton', 'jumlah' => 700000,
            'volume_total' => 4, 'satuan' => 'buah', 'harga_satuan' => 175000,
        ]);
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-RAKET-2', [
            'id_rapbs_periode' => 'PP-RAKET-2', 'id_rapbs' => 'R-RAKET-2',
            'id_periode' => '87', 'jumlah' => 700000,
            'volume' => 4, 'satuan' => 'buah', 'harga_satuan' => 175000, 'soft_delete' => 0,
        ]);
    }

    /** Baris anggaran revisi baru ANG-2 (payload dapat disesuaikan). */
    private function seedNewAnggaranRow(array $overrides = []): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-2', array_merge([
            'id_anggaran' => 'ANG-2', 'tahun_anggaran' => 2026, 'id_ref_sumber_dana' => 1,
            'is_aktif' => 1, 'is_approve' => 1, 'is_revisi' => 1,
            'tanggal_pengajuan' => '2026-11-20 09:00:00', 'tanggal_pengesahan' => '2026-11-21T09:00:00+00:00',
            'last_update' => '2026-11-21T09:00:00+00:00', 'create_date' => '2026-11-20 09:00:00',
        ], $overrides));
    }

    private function raketCandidate(): ?array
    {
        $candidates = app(RpdDisbursementService::class)->candidates(1, 1, [7, 8, 9]);
        foreach ($candidates as $candidate) {
            if ($candidate['description'] === 'Raket Badminton') {
                return $candidate;
            }
        }

        return null;
    }

    public function test_baseline_old_revision_volume_six(): void
    {
        $this->seedOldRevision();

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(6.0, $candidate['volume']);
    }

    /**
     * Tanpa baris anggaran revisi baru di mirror, revisi baru tidak
     * terpilih (inilah celah yang ditutup perbaikan sinkron kanonis:
     * sinkron kini menulis baris anggaran — lihat uji sinkron di
     * bawah).
     */
    public function test_missing_anggaran_mirror_row_keeps_old_volume(): void
    {
        $this->seedOldRevision();
        $this->seedNewRevisionRows();

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(6.0, $candidate['volume']);
    }

    /** Skenario sehat: revisi baru disahkan + last_update terbaru. */
    public function test_new_approved_revision_with_newest_last_update_shows_new_volume(): void
    {
        $this->seedOldRevision();
        $this->seedNewRevisionRows();
        $this->seedNewAnggaranRow();

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(4.0, $candidate['volume']);
    }

    /**
     * Aturan baru (keputusan Wilda 2026-11-29): revisi belum
     * disahkan (is_approve = 0) dengan last_update terbaru tetap
     * dibaca RPD.
     */
    public function test_unapproved_newest_revision_is_read(): void
    {
        $this->seedOldRevision();
        $this->seedNewRevisionRows();
        $this->seedNewAnggaranRow(['is_approve' => 0, 'tanggal_pengesahan' => null]);

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(4.0, $candidate['volume']);
    }

    /** Revisi terbaru yang sudah dihapus (soft_delete = 1) tidak dibaca. */
    public function test_deleted_newest_revision_is_not_read(): void
    {
        $this->seedOldRevision();
        $this->seedNewRevisionRows();
        $this->seedNewAnggaranRow(['soft_delete' => 1]);

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(6.0, $candidate['volume']);
    }

    /**
     * Kriteria pemilihan adalah last_update (keputusan Wilda
     * 2026-11-29): revisi lama yang tersentuh massal sehingga
     * last_update-nya paling baru tetap terpilih, walaupun revisi
     * lain disahkan sesudahnya.
     */
    public function test_mass_touched_old_revision_with_newest_last_update_wins(): void
    {
        $this->seedOldRevision();
        $payload = json_decode((string) DB::connection('school')->table('arkas_mirror_anggaran')->where('source_key', 'ANG-1')->value('payload'), true);
        $payload['last_update'] = '2026-11-28T10:00:00+00:00';
        DB::connection('school')->table('arkas_mirror_anggaran')->where('source_key', 'ANG-1')->update(['payload' => json_encode($payload)]);

        $this->seedNewRevisionRows();
        $this->seedNewAnggaranRow();

        $candidate = $this->raketCandidate();
        $this->assertNotNull($candidate);
        $this->assertSame(6.0, $candidate['volume']);
    }

    /** Perbaikan B: sinkron kanonis menulis baris anggaran ke mirror. */
    public function test_canonical_sync_mirrors_anggaran_rows(): void
    {
        $service = new ArkasSynchronizationServiceV2(Mockery::mock(ArkasBridgeClient::class));
        $saveAnggaran = new ReflectionMethod($service, 'saveAnggaran');
        $saveAnggaran->invoke($service, [
            ['id_anggaran' => 'ANG-9', 'tahun_anggaran' => 2026, 'id_ref_sumber_dana' => 1, 'is_approve' => 0, 'last_update' => '2026-11-21 09:00:00'],
            ['tahun_anggaran' => 2026],
        ]);

        $rows = DB::connection('school')->table('arkas_mirror_anggaran')->pluck('source_key')->all();
        $this->assertSame(['ANG-9'], $rows);

        // Upsert ulang dengan payload berubah memperbarui baris yang sama.
        $saveAnggaran->invoke($service, [
            ['id_anggaran' => 'ANG-9', 'tahun_anggaran' => 2026, 'id_ref_sumber_dana' => 1, 'is_approve' => 1, 'last_update' => '2026-11-22 09:00:00'],
        ]);
        $this->assertSame(1, DB::connection('school')->table('arkas_mirror_anggaran')->count());
        $payload = json_decode((string) DB::connection('school')->table('arkas_mirror_anggaran')->value('payload'), true);
        $this->assertSame(1, $payload['is_approve']);
    }

    /** Kegagalan fetch anggaran tidak menggagalkan sinkron utama. */
    public function test_load_anggaran_failure_returns_null(): void
    {
        $bridge = Mockery::mock(ArkasBridgeClient::class);
        $bridge->shouldReceive('execute')->andThrow(new \RuntimeException('bridge mati'));
        $service = new ArkasSynchronizationServiceV2($bridge);

        $loadAnggaran = new ReflectionMethod($service, 'loadAnggaran');
        $result = $loadAnggaran->invoke($service, new ArkasSource, FiscalYear::query()->find(1), null);

        $this->assertNull($result);
    }
}
