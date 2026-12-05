<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanExcelService;
use App\Services\RkasPlanJuknisMapper;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class RkasPlanExcelTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2027;

    private User $actor;

    private School $school;

    private RkasPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(storage_path('framework/testing/rkas-plan-excel'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan-excel/school-dbs'));
        DB::purge('school');

        $this->school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN-EXCEL',
            'name' => 'SMP Negeri 2 Ranto Baek',
            'address' => 'Ranto Baek',
            'desa' => 'Ranto Baek',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($this->school);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $this->year2027 = FiscalYear::query()->create(['id' => 2, 'year' => 2027, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        $this->actor = User::factory()->create(['role' => 'ADMIN', 'school_id' => $this->school->id]);
        $this->actingAs($this->actor);
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $this->school->id,
            'active_fiscal_year_id' => 1,
            'active_fund_source_id' => 1,
        ]);

        DB::connection('school')->table('school_profiles')->insert([
            'fiscal_year_id' => $this->year2027->id,
            'principal_name' => 'Kepala Sekolah Uji',
            'principal_nip' => '197001012000011001',
            'treasurer_name' => 'Bendahara Uji',
            'treasurer_nip' => '198001012005011002',
            'committee_name' => 'Komite Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->plan = $this->balancedPlan();
    }

    protected function tearDown(): void
    {
        DB::purge('school');

        parent::tearDown();
    }

    /**
     * Rencana seimbang patuh juknis: pagu Rp 120 jt, tiap
     * triwulan tepat Rp 30 jt; Buku Modal 25%, Honor 10%,
     * Pemeliharaan 15%.
     */
    private function balancedPlan(): RkasPlan
    {
        $plan = app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 120000000,
            'title' => 'Rencana RKAS 2027',
        ], $this->actor->id);

        $base = [
            'rkas_plan_id' => $plan->id,
            'program_code' => '06',
            'program_name' => 'Program Pengelolaan',
            'sub_program_code' => '06.05',
            'sub_program_name' => 'Sub Program Pengelolaan',
            'activity_code' => '06.05.08',
            'activity_name' => 'Kegiatan Pengelolaan',
            'source' => 'manual',
        ];
        RkasPlanItem::query()->create($base + [
            'account_code' => '5.2.05.01.01.0001',
            'description' => 'Buku Perpustakaan',
            'unit' => 'eksemplar',
            'unit_price' => 1000000,
            'vol_b01' => 30,
            'sort_order' => 1,
        ]);
        RkasPlanItem::query()->create($base + [
            'account_code' => '5.1.02.02.01.0021',
            'description' => 'Honorarium Guru Tamu',
            'unit' => 'orang',
            'unit_price' => 500000,
            'vol_b04' => 24,
            'sort_order' => 2,
        ]);
        RkasPlanItem::query()->create($base + [
            'account_code' => '5.1.02.03.01.0001',
            'description' => 'Pemeliharaan Gedung',
            'unit' => 'paket',
            'unit_price' => 600000,
            'vol_b05' => 30,
            'sort_order' => 3,
        ]);
        RkasPlanItem::query()->create(array_merge($base, [
            'activity_code' => '06.05.09',
            'activity_name' => 'Kegiatan Lainnya',
        ]) + [
            'account_code' => '5.1.02.01.01.0005',
            'description' => '=HYPERLINK("https://example.invalid/","klik")',
            'unit' => 'paket',
            'unit_price' => 1000000,
            'vol_b08' => 30,
            'sort_order' => 4,
        ]);
        RkasPlanItem::query()->create(array_merge($base, [
            'activity_code' => '06.05.09',
            'activity_name' => 'Kegiatan Lainnya',
        ]) + [
            'account_code' => '5.1.02.01.01.0024',
            'description' => 'ATK',
            'unit' => 'paket',
            'unit_price' => 1000000,
            'vol_b11' => 30,
            'sort_order' => 5,
        ]);

        return $plan->fresh(['items', 'fiscalYear', 'fundSource']);
    }

    private function export(RkasPlan $plan): string
    {
        $profile = DB::connection('school')->table('school_profiles')
            ->where('fiscal_year_id', $plan->fiscal_year_id)
            ->first();

        return app(RkasPlanExcelService::class)->export($plan, $this->school, $profile);
    }

    private function findRow(Worksheet $sheet, string $column, string $value): ?int
    {
        for ($row = 1; $row <= $sheet->getHighestRow(); $row++) {
            if ((string) $sheet->getCell($column.$row)->getValue() === $value) {
                return $row;
            }
        }

        return null;
    }

    public function test_export_builds_kertas_kerja_with_hierarchy_formulas_and_balanced_totals(): void
    {
        $path = $this->export($this->plan);
        try {
            $book = IOFactory::load($path);
            $this->assertSame(['Rencana RKAS 2027', 'Input ARKAS'], $book->getSheetNames());
            $sheet = $book->getSheetByName('Rencana RKAS 2027');

            $this->assertNotNull($this->findRow($sheet, 'A', 'RENCANA KERJA DAN ANGGARAN SEKOLAH (RKAS)'));
            $this->assertNotNull($this->findRow($sheet, 'A', 'TAHUN ANGGARAN : 2027'));
            $this->assertNotNull($this->findRow($sheet, 'C', 'SMP Negeri 2 Ranto Baek'));
            $paguRow = $this->findRow($sheet, 'A', 'Total Pagu');
            $this->assertNotNull($paguRow);
            $this->assertSame(120000000.0, (float) $sheet->getCell('C'.$paguRow)->getValue());

            $this->assertNotNull($this->findRow($sheet, 'D', 'Program Pengelolaan'));
            $this->assertNotNull($this->findRow($sheet, 'D', 'Kegiatan Pengelolaan'));
            $this->assertNotNull($this->findRow($sheet, 'D', 'Kegiatan Lainnya'));

            $itemRow = $this->findRow($sheet, 'D', 'Buku Perpustakaan');
            $this->assertNotNull($itemRow);
            $this->assertSame('5.2.05.01.01.0001', (string) $sheet->getCell('B'.$itemRow)->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B'.$itemRow)->getDataType());
            $this->assertSame(30000000.0, (float) $sheet->getCell('I'.$itemRow)->getValue());
            $this->assertSame(DataType::TYPE_FORMULA, $sheet->getCell('U'.$itemRow)->getDataType());
            $this->assertEqualsWithDelta(30000000.0, (float) $sheet->getCell('U'.$itemRow)->getCalculatedValue(), 0.01);
            $this->assertEqualsWithDelta(30000000.0, (float) $sheet->getCell('H'.$itemRow)->getCalculatedValue(), 0.01);

            $activityRow = $this->findRow($sheet, 'D', 'Kegiatan Pengelolaan');
            $this->assertEqualsWithDelta(60000000.0, (float) $sheet->getCell('H'.$activityRow)->getCalculatedValue(), 0.01);
            $this->assertEqualsWithDelta(30000000.0, (float) $sheet->getCell('V'.$activityRow)->getCalculatedValue(), 0.01);

            $totalRow = $this->findRow($sheet, 'D', 'JUMLAH');
            $this->assertNotNull($totalRow);
            $this->assertEqualsWithDelta(120000000.0, (float) $sheet->getCell('H'.$totalRow)->getCalculatedValue(), 0.01);
            foreach (['U', 'V', 'W', 'X'] as $column) {
                $this->assertEqualsWithDelta(30000000.0, (float) $sheet->getCell($column.$totalRow)->getCalculatedValue(), 0.01, $column);
            }

            $differenceRow = $this->findRow($sheet, 'D', 'Selisih (Jumlah − Target)');
            $this->assertNotNull($differenceRow);
            foreach (['H', 'U', 'V', 'W', 'X'] as $column) {
                $this->assertEqualsWithDelta(0.0, (float) $sheet->getCell($column.$differenceRow)->getCalculatedValue(), 0.01, $column);
            }

            $this->assertNotNull($this->findRow($sheet, 'A', 'Komite Uji'));
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_export_juknis_summary_matches_mapper(): void
    {
        $path = $this->export($this->plan);
        try {
            $sheet = IOFactory::load($path)->getSheetByName('Rencana RKAS 2027');
            $expected = app(RkasPlanJuknisMapper::class)->summary($this->plan);

            foreach ($expected['components'] as $component) {
                $row = $this->findRow($sheet, 'A', $component['label']);
                $this->assertNotNull($row, $component['label']);
                $this->assertEqualsWithDelta($component['amount'], (float) $sheet->getCell('B'.$row)->getCalculatedValue(), 0.01, $component['label']);
                $this->assertEqualsWithDelta($component['percent'] / 100, (float) $sheet->getCell('C'.$row)->getCalculatedValue(), 0.0001, $component['label']);
                $this->assertSame('Sesuai', (string) $sheet->getCell('E'.$row)->getValue());
            }
            $this->assertNotNull($this->findRow($sheet, 'A', 'Juknis lulus: ketiga komponen dalam batas.'));
        } finally {
            @unlink($path);
        }
    }

    public function test_input_arkas_sheet_lists_only_months_with_volume(): void
    {
        $path = $this->export($this->plan);
        try {
            $sheet = IOFactory::load($path)->getSheetByName('Input ARKAS');
            $this->assertSame(6, $sheet->getHighestRow());
            $this->assertSame('Program', (string) $sheet->getCell('A1')->getValue());
            $this->assertSame('Bulan', (string) $sheet->getCell('J1')->getValue());

            $this->assertSame('Buku Perpustakaan', (string) $sheet->getCell('E2')->getValue());
            $this->assertSame(30.0, (float) $sheet->getCell('F2')->getValue());
            $this->assertEqualsWithDelta(30000000.0, (float) $sheet->getCell('I2')->getCalculatedValue(), 0.01);
            $this->assertSame('Januari', (string) $sheet->getCell('J2')->getValue());
            $this->assertSame('Triwulan 1', (string) $sheet->getCell('K2')->getValue());

            $augustRow = $this->findRow($sheet, 'J', 'Agustus');
            $this->assertNotNull($augustRow);
            $this->assertSame('Triwulan 3', (string) $sheet->getCell('K'.$augustRow)->getValue());
            $this->assertSame('5.1.02.01.01.0005', (string) $sheet->getCell('D'.$augustRow)->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D'.$augustRow)->getDataType());
        } finally {
            @unlink($path);
        }
    }

    public function test_draft_marker_and_formula_like_text_stays_literal(): void
    {
        $formulaLikeText = '=HYPERLINK("https://example.invalid/","klik")';

        $path = $this->export($this->plan);
        try {
            $sheet = IOFactory::load($path)->getSheetByName('Rencana RKAS 2027');
            $this->assertNotNull($this->findRow($sheet, 'A', 'DRAF — BELUM FINAL'));
            $row = $this->findRow($sheet, 'D', $formulaLikeText);
            $this->assertNotNull($row);
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D'.$row)->getDataType());
        } finally {
            @unlink($path);
        }

        app(RkasPlanService::class)->finalize($this->plan, $this->actor->id);
        $path = $this->export($this->plan->fresh(['items', 'fiscalYear', 'fundSource']));
        try {
            $sheet = IOFactory::load($path)->getSheetByName('Rencana RKAS 2027');
            $this->assertNull($this->findRow($sheet, 'A', 'DRAF — BELUM FINAL'));
        } finally {
            @unlink($path);
        }
    }

    public function test_excel_route_downloads_file_and_records_audit(): void
    {
        $response = $this->get(route('rkas-plan.excel', $this->plan->id));
        $response->assertOk();
        $downloaded = $response->baseResponse->getFile();
        $this->assertNotNull($downloaded);
        $this->assertStringEndsWith('.xlsx', $downloaded->getFilename());

        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $this->plan->id,
            'action' => 'export',
        ], 'school');
    }
}
