<?php

namespace Tests\Feature;

use App\Models\ArkasSource;
use App\Models\School;
use App\Services\ArkasBridgeClient;
use App\Services\ArkasFixedMirrorService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

/**
 * Sinkron mirror lajur sekolah harus membersihkan baris basi: sisa
 * sinkron dari path sekolah lain (pernah terjadi di SDN 318) tidak
 * boleh menumpuk di mirror dan mengalahkan data sekolah sendiri pada
 * halaman Penganggaran.
 */
class ArkasFixedMirrorPruneTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(storage_path('framework/testing/mirror-prune'));
        config()->set('spj.databases_root', storage_path('framework/testing/mirror-prune/school-dbs'));
        DB::purge('school');

        $this->school = School::query()->create([
            'npsn' => '10208183',
            'school_code' => 'SCH-318',
            'name' => 'SD NEGERI 318 BANGUN SAROHA',
        ]);
        app(SchoolDatabaseManager::class)->provision($this->school);
    }

    protected function tearDown(): void
    {
        DB::purge('school');
        Mockery::close();
        parent::tearDown();
    }

    private function seedMirrorRow(string $table, string $key, array $payload): void
    {
        DB::connection('school')->table($table)->insert([
            'source_key' => $key,
            'payload' => json_encode($payload),
            'source_hash' => hash('sha256', json_encode($payload)),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_school_sync_prunes_rows_from_a_foreign_source(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-OWN', ['ID_ANGGARAN' => 'ANG-OWN', 'TAHUN_ANGGARAN' => '2026', 'ID_REF_SUMBER_DANA' => '1']);
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-FOREIGN', ['ID_ANGGARAN' => 'ANG-FOREIGN', 'TAHUN_ANGGARAN' => '2026', 'ID_REF_SUMBER_DANA' => '1']);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'OWN-1', ['ID_RAPBS' => 'OWN-1', 'ID_ANGGARAN' => 'ANG-OWN', 'JUMLAH' => '1000']);
        $this->seedMirrorRow('arkas_mirror_rapbs', 'FOREIGN-1', ['ID_RAPBS' => 'FOREIGN-1', 'ID_ANGGARAN' => 'ANG-FOREIGN', 'JUMLAH' => '9999']);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-OWN', ['ID_KAS_UMUM' => 'KAS-OWN', 'ID_ANGGARAN' => 'ANG-OWN', 'JUMLAH' => '500']);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'KAS-FOREIGN', ['ID_KAS_UMUM' => 'KAS-FOREIGN', 'ID_ANGGARAN' => 'ANG-FOREIGN', 'JUMLAH' => '700']);

        $bridge = Mockery::mock(ArkasBridgeClient::class);
        $bridge->shouldReceive('execute')->andReturnUsing(function ($source, string $command, $year = null, $table = null): string {
            if ($command === 'identity') {
                return "NPSN|10208183\nNAMA_SEKOLAH|SD NEGERI 318 BANGUN SAROHA";
            }
            if ($command === 'bku') {
                return "FIELDS|ID_KAS_UMUM|ID_ANGGARAN|JUMLAH|KATEGORI_BKU\nDATA|KAS-OWN|ANG-OWN|500|BELANJA";
            }
            if ($command === 'rows' && $table === 'anggaran') {
                return "FIELDS|ID_ANGGARAN|TAHUN_ANGGARAN|ID_REF_SUMBER_DANA\nDATA|ANG-OWN|2026|1";
            }
            if ($command === 'rows' && $table === 'rapbs') {
                return "FIELDS|ID_RAPBS|ID_ANGGARAN|JUMLAH\nDATA|OWN-1|ANG-OWN|1000";
            }

            return 'FIELDS|ID';
        });
        $this->app->instance(ArkasBridgeClient::class, $bridge);

        $source = ArkasSource::query()->create([
            'school_id' => $this->school->id,
            'database_path' => 'D:\arkas\arkas.318.db',
            'bridge_path' => 'D:\arkas\ArkasBridge.exe',
            'database_password' => 'rahasia-uji',
        ]);

        $summary = app(ArkasFixedMirrorService::class)->syncSchool($source);

        $rapbsKeys = DB::connection('school')->table('arkas_mirror_rapbs')->pluck('source_key')->all();
        $anggaranKeys = DB::connection('school')->table('arkas_mirror_anggaran')->pluck('source_key')->all();
        $kasKeys = DB::connection('school')->table('arkas_mirror_kas_umum')->pluck('source_key')->all();

        $this->assertSame(['OWN-1'], $rapbsKeys);
        $this->assertSame(['ANG-OWN'], $anggaranKeys);
        $this->assertSame(['KAS-OWN'], $kasKeys);
        $this->assertSame(3, $summary['pruned']);
        $this->assertSame(1, $summary['tables']['rapbs']['pruned']);
        $this->assertSame(1, $summary['tables']['anggaran']['pruned']);
        $this->assertSame(1, $summary['tables']['kas_umum']['pruned']);
    }

    public function test_empty_fetch_never_prunes(): void
    {
        $this->seedMirrorRow('arkas_mirror_rapbs', 'OWN-1', ['ID_RAPBS' => 'OWN-1', 'ID_ANGGARAN' => 'ANG-OWN', 'JUMLAH' => '1000']);
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-OWN', ['ID_ANGGARAN' => 'ANG-OWN', 'TAHUN_ANGGARAN' => '2026', 'ID_REF_SUMBER_DANA' => '1']);

        $bridge = Mockery::mock(ArkasBridgeClient::class);
        $bridge->shouldReceive('execute')->andReturnUsing(function ($source, string $command, $year = null, $table = null): string {
            if ($command === 'identity') {
                return "NPSN|10208183\nNAMA_SEKOLAH|SD NEGERI 318 BANGUN SAROHA";
            }
            if ($command === 'rows' && $table === 'anggaran') {
                return "FIELDS|ID_ANGGARAN|TAHUN_ANGGARAN|ID_REF_SUMBER_DANA\nDATA|ANG-OWN|2026|1";
            }

            return 'FIELDS|ID';
        });
        $this->app->instance(ArkasBridgeClient::class, $bridge);

        $source = ArkasSource::query()->create([
            'school_id' => $this->school->id,
            'database_path' => 'D:\arkas\arkas.318.db',
            'bridge_path' => 'D:\arkas\ArkasBridge.exe',
            'database_password' => 'rahasia-uji',
        ]);

        app(ArkasFixedMirrorService::class)->syncSchool($source);

        // rapbs terbaca kosong (dijaga: fetch kosong tidak menghapus),
        // jadi baris milik sendiri tetap utuh.
        $this->assertSame(['OWN-1'], DB::connection('school')->table('arkas_mirror_rapbs')->pluck('source_key')->all());
    }

    public function test_sync_is_blocked_when_source_npsn_differs(): void
    {
        $this->seedMirrorRow('arkas_mirror_rapbs', 'OWN-1', ['ID_RAPBS' => 'OWN-1', 'ID_ANGGARAN' => 'ANG-OWN', 'JUMLAH' => '1000']);

        $bridge = Mockery::mock(ArkasBridgeClient::class);
        $bridge->shouldReceive('execute')->andReturnUsing(function ($source, string $command, $year = null, $table = null): string {
            if ($command === 'identity') {
                // Database sekolah lain (SDN 316 Ranto Panjang).
                return "NPSN|10208246\nNAMA_SEKOLAH|SD NEGERI 316 RANTO PANJANG";
            }

            return "FIELDS|ID_RAPBS|ID_ANGGARAN|JUMLAH\nDATA|LAIN-1|ANG-LAIN|9999";
        });
        $this->app->instance(ArkasBridgeClient::class, $bridge);

        $source = ArkasSource::query()->create([
            'school_id' => $this->school->id,
            'database_path' => 'D:\arkas\arkas.316.db',
            'bridge_path' => 'D:\arkas\ArkasBridge.exe',
            'database_password' => 'rahasia-uji',
        ]);

        try {
            app(ArkasFixedMirrorService::class)->syncSchool($source);
            $this->fail('Sinkronisasi seharusnya digagalkan oleh penjaga NPSN.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('10208246', $e->getMessage());
            $this->assertStringContainsString('10208183', $e->getMessage());
            $this->assertStringContainsString('tidak sama dengan NPSN sekolah', $e->getMessage());
        }

        // Tidak ada satu baris pun yang tertarik atau terhapus.
        $this->assertSame(['OWN-1'], DB::connection('school')->table('arkas_mirror_rapbs')->pluck('source_key')->all());
    }
}
