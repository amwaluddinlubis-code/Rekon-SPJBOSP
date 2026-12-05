<?php

namespace Tests\Feature;

use App\Livewire\RkasPlanEditor;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanRaporService;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class RkasPlanRaporTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2026;

    private FiscalYear $year2027;

    private User $actor;

    /** @var array<int, string> */
    private array $fixturePaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pola RkasPlanEditorTest: database file sekolah terisolasi.
        File::deleteDirectory(storage_path('framework/testing/rkas-plan-rapor'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan-rapor/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN-RAPOR',
            'name' => 'SMP Negeri 2 Ranto Baek',
            'address' => 'Ranto Baek',
            'desa' => 'Ranto Baek',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $this->year2026 = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $this->year2027 = FiscalYear::query()->create(['id' => 2, 'year' => 2027, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        $this->actor = User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]);
        $this->actingAs($this->actor);
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $this->year2026->id,
            'active_fund_source_id' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->fixturePaths as $path) {
            @unlink($path);
        }
        DB::purge('school');

        parent::tearDown();
    }

    /** Rencana pagu 120 jt → target 30 jt per triwulan. */
    private function makePlan(): RkasPlan
    {
        return app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 120000000,
            'title' => 'Rencana Rapor',
        ], $this->actor->id);
    }

    private function makeItem(RkasPlan $plan, string $description, string $activityName, float $price, array $volumes): RkasPlanItem
    {
        $attributes = [
            'rkas_plan_id' => $plan->id,
            'program_code' => '05',
            'program_name' => 'Program Pengelolaan Pendidikan',
            'sub_program_code' => '05.08',
            'sub_program_name' => 'Sub Program Sarana',
            'activity_code' => '05.08.01',
            'activity_name' => $activityName,
            'account_code' => '5.1.02.01.01.0024',
            'account_name' => 'Belanja ATK',
            'description' => $description,
            'unit' => 'paket',
            'unit_price' => $price,
            'source' => 'tahun_lalu',
        ];
        foreach ($volumes as $month => $volume) {
            $attributes[sprintf('vol_b%02d', $month)] = $volume;
        }

        return RkasPlanItem::query()->create($attributes);
    }

    /** Master normalisasi tahun basis untuk item manual. */
    private function seedMasterBaseYear(): void
    {
        DB::connection('school')->table('arkas_rkas_items')->insert([
            'fiscal_year_id' => $this->year2026->id,
            'fund_source_id' => 1,
            'source_rapbs_id' => 'RAPBS-TRIPLEK',
            'activity_code' => '05.08.01.',
            'activity_name' => 'Pemeliharaan Prasarana Lahan, Bangunan dan Ruang',
            'account_code' => '5.1.02.03.03.0010',
            'description' => 'Triplek',
            'amount' => 5250000,
            'payload' => json_encode([
                'ID_RAPBS' => 'RAPBS-TRIPLEK', 'KODE_KEGIATAN' => '05.08.01.',
                'NAMA_KEGIATAN' => 'Pemeliharaan Prasarana Lahan, Bangunan dan Ruang',
                'KODE_REKENING' => '5.1.02.03.03.0010', 'URAIAN' => 'Triplek', 'SATUAN' => 'lembar',
                'HARGA_SATUAN' => '125000', 'VOL_TW3' => '25', 'VOL_TW4' => '17',
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Fixture xlsx meniru keluaran aplikasi rekomendasi:
     * tiga sheet (RKT, RKJP, ARKAS); sheet ARKAS berisi
     * judul + identitas sekolah, header pada baris 6, baris
     * data, dan baris TOTAL di akhir.
     *
     * @param  array<int, array{kegiatan:string, uraian:string, bulan:string, jumlah:float, satuan:string, harga:float}>  $rows
     */
    private function makeRecommendationFile(array $rows, string $schoolName = 'SMP Negeri 2 Ranto Baek', string $npsn = '10260756'): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('RKT');
        $book->createSheet()->setTitle('RKJP');
        $sheet = $book->createSheet();
        $sheet->setTitle('ARKAS');

        $sheet->fromArray([
            ['LEMBAR KERJA RANCANGAN ARKAS'],
            ['Nama Satuan Pendidikan', $schoolName],
            ['NPSN', $npsn],
            ['Berdasarkan Rapor Pendidikan Tahun', 2026],
            [],
            ['No', 'Kegiatan Benahi', 'Penjelasan Implementasi Kegiatan', 'Kegiatan ARKAS', 'Uraian Kegiatan ARKAS', 'Bulan Dianggarkan', 'Jumlah', 'Satuan', 'Harga Satuan (Rp)', 'Total (Rp)'],
        ], null, 'A1');

        $total = 0.0;
        foreach ($rows as $index => $row) {
            $rowTotal = $row['jumlah'] * $row['harga'];
            $total += $rowTotal;
            $sheet->fromArray([[
                $index + 1,
                'Kegiatan Benahi Contoh',
                'Penjelasan contoh implementasi kegiatan.',
                $row['kegiatan'],
                $row['uraian'],
                $row['bulan'],
                $row['jumlah'],
                $row['satuan'],
                $row['harga'],
                $rowTotal,
            ]], null, 'A'.(7 + $index));
        }
        $sheet->fromArray([['', '', '', '', 'TOTAL', '', '', '', '', $total]], null, 'A'.(7 + count($rows)));

        $path = tempnam(sys_get_temp_dir(), 'rekomendasi-rapor-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        $this->fixturePaths[] = $path;

        return $path;
    }

    public function test_parse_recommendation_file_reads_arkas_sheet_and_skips_total(): void
    {
        $path = $this->makeRecommendationFile([
            ['kegiatan' => 'Pengembangan kegiatan pembelajaran', 'uraian' => 'ATK dan bahan pendukung kegiatan', 'bulan' => 'Februari', 'jumlah' => 1, 'satuan' => 'Paket', 'harga' => 500000],
            ['kegiatan' => 'Pengembangan kegiatan pembelajaran', 'uraian' => 'Konsumsi pelaksanaan kegiatan', 'bulan' => 'Maret', 'jumlah' => 20, 'satuan' => 'Orang', 'harga' => 30000],
        ]);

        $rows = app(RkasPlanRaporService::class)->parseRecommendationFile($path);

        $this->assertCount(2, $rows);
        $this->assertSame('Pengembangan kegiatan pembelajaran', $rows[0]['kegiatan']);
        $this->assertSame('ATK dan bahan pendukung kegiatan', $rows[0]['uraian']);
        $this->assertSame('Februari', $rows[0]['bulan']);
        $this->assertSame(1.0, $rows[0]['jumlah']);
        $this->assertSame('Paket', $rows[0]['satuan']);
        $this->assertSame(500000.0, $rows[0]['harga']);
        $this->assertSame(20.0, $rows[1]['jumlah']);
        $this->assertNull($rows[0]['activity_code']);
        $this->assertNull($rows[0]['account_code']);
    }

    public function test_parse_three_school_fixtures(): void
    {
        $schools = [
            ['SD Negeri 316 Ranto Panjang', '10208246', 3],
            ['SD Negeri 318 Bangun Saroha', '10208183', 2],
            ['SMP Negeri 2 Ranto Baek', '10260756', 4],
        ];

        foreach ($schools as [$name, $npsn, $count]) {
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['kegiatan' => 'Kegiatan Contoh '.$i, 'uraian' => 'Uraian contoh '.$i, 'bulan' => 'April', 'jumlah' => $i, 'satuan' => 'Paket', 'harga' => 100000 * $i];
            }
            $parsed = app(RkasPlanRaporService::class)->parseRecommendationFile(
                $this->makeRecommendationFile($rows, $name, $npsn)
            );
            $this->assertCount($count, $parsed, 'Fixture '.$name.' harus terbaca '.$count.' baris.');
        }
    }

    public function test_parse_rejects_file_without_arkas_header(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Lainnya');
        $book->getActiveSheet()->fromArray([['Bukan file rekomendasi']], null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'bukan-rekomendasi-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        $this->fixturePaths[] = $path;

        try {
            app(RkasPlanRaporService::class)->parseRecommendationFile($path);
            $this->fail('File tanpa sheet/header ARKAS seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('ARKAS', $exception->errors()['rapor'][0]);
        }
    }

    public function test_import_flags_matching_items_without_changing_numbers(): void
    {
        $plan = $this->makePlan();
        $matched = $this->makeItem($plan, 'ATK dan bahan pendukung kegiatan pembelajaran', 'Pengembangan Kegiatan Pembelajaran', 500000, [2 => 3, 5 => 2]);
        $unmatchedItem = $this->makeItem($plan, 'Triplek 3 mm', 'Pemeliharaan Prasarana', 125000, [8 => 10]);
        $before = $matched->fresh()->only(['unit_price', 'vol_b02', 'vol_b05', 'description', 'account_code']);

        $path = $this->makeRecommendationFile([
            ['kegiatan' => 'Pengembangan kegiatan pembelajaran', 'uraian' => 'ATK dan bahan pendukung kegiatan', 'bulan' => 'Februari', 'jumlah' => 1, 'satuan' => 'Paket', 'harga' => 500000],
            ['kegiatan' => 'Kegiatan yang sama sekali berbeda', 'uraian' => 'Pengadaan alat laboratorium bahasa', 'bulan' => 'Agustus', 'jumlah' => 2, 'satuan' => 'Unit', 'harga' => 2500000],
        ]);

        $result = app(RkasPlanRaporService::class)->importAndFlag($plan, $path, $this->actor->id);

        $this->assertSame(2, $result['rows']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame(1, $result['flagged']);
        $this->assertCount(1, $result['unmatched']);
        $this->assertSame('Pengadaan alat laboratorium bahasa', $result['unmatched'][0]['uraian']);

        $this->assertTrue($matched->fresh()->priority_flag);
        $this->assertFalse($unmatchedItem->fresh()->priority_flag);
        // Pencocokan tidak mengubah angka item.
        $this->assertSame($before, $matched->fresh()->only(['unit_price', 'vol_b02', 'vol_b05', 'description', 'account_code']));
        $this->assertSame('tahun_lalu', $matched->fresh()->source);
    }

    public function test_toggle_priority_manual(): void
    {
        $plan = $this->makePlan();
        $item = $this->makeItem($plan, 'Kertas HVS A4', 'Pengelolaan Administrasi', 55000, [1 => 10]);
        $service = app(RkasPlanRaporService::class);

        $service->togglePriority($item, $this->actor->id);
        $this->assertTrue($item->fresh()->priority_flag);

        $service->togglePriority($item->fresh(), $this->actor->id);
        $this->assertFalse($item->fresh()->priority_flag);
    }

    public function test_priority_summary_counts_amount_and_percent(): void
    {
        $plan = $this->makePlan();
        $flagged = $this->makeItem($plan, 'Buku Teks', 'Pengadaan Buku', 100000, [1 => 300]);
        $flagged->update(['priority_flag' => true]);
        $this->makeItem($plan, 'ATK', 'Pengelolaan Administrasi', 50000, [1 => 10]);

        $summary = app(RkasPlanRaporService::class)->prioritySummary($plan->fresh());

        $this->assertSame(1, $summary['items']);
        $this->assertSame(30000000.0, $summary['amount']);
        $this->assertEqualsWithDelta(25.0, $summary['percent'], 0.001);
    }

    public function test_final_plan_rejects_import_and_toggle(): void
    {
        $plan = $this->makePlan();
        $item = $this->makeItem($plan, 'Item Final', 'Pengadaan Buku', 1000000, [1 => 30, 4 => 30, 7 => 30, 10 => 30]);
        $item->update(['account_code' => '5.2.05.01.01.0001']);
        app(RkasPlanService::class)->finalize($plan, $this->actor->id);
        $this->assertTrue($plan->fresh()->isFinal());

        $path = $this->makeRecommendationFile([
            ['kegiatan' => 'Pengadaan Buku', 'uraian' => 'Item Final', 'bulan' => 'Januari', 'jumlah' => 1, 'satuan' => 'Paket', 'harga' => 1000000],
        ]);
        $service = app(RkasPlanRaporService::class);

        try {
            $service->importAndFlag($plan->fresh(), $path, $this->actor->id);
            $this->fail('Impor pada rencana final seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('final terkunci', $exception->errors()['plan'][0]);
        }

        try {
            $service->togglePriority($item->fresh(), $this->actor->id);
            $this->fail('Toggle penanda pada rencana final seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('final terkunci', $exception->errors()['plan'][0]);
        }

        $this->assertFalse($item->fresh()->priority_flag);
    }

    public function test_livewire_import_then_use_usulan_adds_rapor_item(): void
    {
        $this->seedMasterBaseYear();
        $plan = $this->makePlan();
        $path = $this->makeRecommendationFile([
            ['kegiatan' => 'Pengembangan kegiatan pembelajaran', 'uraian' => 'Bahan dan media kegiatan literasi numerasi', 'bulan' => 'Mei', 'jumlah' => 2, 'satuan' => 'Paket', 'harga' => 750000],
        ]);

        $editor = Livewire::test(RkasPlanEditor::class, ['planId' => $plan->id])
            ->set('raporFile', UploadedFile::fake()->createWithContent('rekomendasi.xlsx', (string) file_get_contents($path)))
            ->call('importRapor');

        $editor->assertCount('raporUsulan', 1);

        $editor->call('useUsulan', 0)
            ->assertSet('newDescription', 'Bahan dan media kegiatan literasi numerasi')
            ->assertSet('newUnit', 'Paket')
            ->assertSet('newSource', 'rapor')
            ->set('newActivityCode', '05.08.01')
            ->set('newAccountCode', '5.1.02.03.03.0010')
            ->call('addItem');

        $item = RkasPlanItem::query()->where('rkas_plan_id', $plan->id)->first();
        $this->assertNotNull($item);
        $this->assertSame('rapor', $item->source);
        $this->assertTrue($item->priority_flag);
        $this->assertSame(750000.0, (float) $item->unit_price);
        $this->assertSame(2.0, $item->monthVolume(5));
        $editor->assertCount('raporUsulan', 0);
    }

    public function test_livewire_toggle_priority_on_item_row(): void
    {
        $plan = $this->makePlan();
        $item = $this->makeItem($plan, 'Konsumsi Rapat', 'Pengelolaan Administrasi', 30000, [3 => 20]);

        Livewire::test(RkasPlanEditor::class, ['planId' => $plan->id])
            ->call('togglePriority', $item->id)
            ->assertSee('Prioritas Rapor');

        $this->assertTrue($item->fresh()->priority_flag);
    }
}
