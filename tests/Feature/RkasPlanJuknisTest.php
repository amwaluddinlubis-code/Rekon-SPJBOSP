<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\RkasPlanJuknisRule;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanItemService;
use App\Services\RkasPlanJuknisMapper;
use App\Services\RkasPlanRecommendationService;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Tahap 4 Perencanaan RKAS: validasi juknis 20/20/20
 * (Honor maks 20% pola 5.1.02.02.01.002X, Pemeliharaan
 * Sarpras maks 20% 5.1.02.03.*, Penyediaan Buku Modal
 * min 20% 5.2.05.XX.XX.XX) — pelanggaran memblokir
 * finalisasi (keputusan Wilda 2026-12-05).
 */
class RkasPlanJuknisTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2026;

    private FiscalYear $year2027;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola RkasPlanTest: database file sekolah terisolasi.
        File::deleteDirectory(storage_path('framework/testing/rkas-plan-juknis'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan-juknis/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN-JUKNIS',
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
        DB::purge('school');

        parent::tearDown();
    }

    /** Rencana pagu 120 jt → target 30 jt per triwulan. */
    private function makePlan(): RkasPlan
    {
        return app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 120000000,
            'title' => 'Rencana Juknis',
        ], $this->actor->id);
    }

    /**
     * Item rata per bulan: jumlah per bulan = $monthlyAmount,
     * sehingga akumulasi tiap triwulan = 3 × $monthlyAmount.
     */
    private function makeMonthlyItem(RkasPlan $plan, string $accountCode, string $description, float $monthlyAmount): RkasPlanItem
    {
        $attributes = [
            'rkas_plan_id' => $plan->id,
            'account_code' => $accountCode,
            'description' => $description,
            'unit' => 'paket',
            'unit_price' => $monthlyAmount,
            'source' => 'manual',
        ];
        for ($month = 1; $month <= 12; $month++) {
            $attributes[sprintf('vol_b%02d', $month)] = 1;
        }

        return RkasPlanItem::query()->create($attributes);
    }

    public function test_component_mapping_boundaries(): void
    {
        $mapper = app(RkasPlanJuknisMapper::class);

        // Honor: pola 5.1.02.02.01.002X (X = digit terakhir bervariasi).
        $this->assertSame('honor', $mapper->componentFor('5.1.02.02.01.0021'));
        $this->assertSame('honor', $mapper->componentFor('5.1.02.02.01.0029'));
        $this->assertSame('honor', $mapper->componentFor('5.1.02.02.01.002'));
        // Kode mirip yang bukan honor.
        $this->assertNull($mapper->componentFor('5.1.02.02.01.0010'));
        $this->assertNull($mapper->componentFor('5.1.02.02.01.0063')); // telepon
        $this->assertNull($mapper->componentFor('5.1.02.02.02.0021'));

        // Pemeliharaan Sarpras: 5.1.02.03.*
        $this->assertSame('pemeliharaan', $mapper->componentFor('5.1.02.03.03.0010'));
        $this->assertSame('pemeliharaan', $mapper->componentFor('5.1.02.03'));
        $this->assertNull($mapper->componentFor('5.1.02.04.01.0001'));

        // Buku Modal: 5.2.05.XX.XX.XX; modal lain bukan buku.
        $this->assertSame('buku_modal', $mapper->componentFor('5.2.05.01.01.0001'));
        $this->assertSame('buku_modal', $mapper->componentFor('5.2.05.'));
        $this->assertNull($mapper->componentFor('5.2.02.01.01.0001'));

        // Netral / kosong.
        $this->assertNull($mapper->componentFor('5.1.02.01.01.0024'));
        $this->assertNull($mapper->componentFor(''));
        $this->assertNull($mapper->componentFor('  '));
    }

    public function test_finalize_blocked_by_honor_over_limit(): void
    {
        $plan = $this->makePlan();
        // Honor 30 jt (25%), buku 30 jt (25%), netral 60 jt.
        $this->makeMonthlyItem($plan, '5.1.02.02.01.0021', 'Honorarium', 2500000);
        $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 2500000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 5000000);

        try {
            app(RkasPlanService::class)->finalize($plan, $this->actor->id);
            $this->fail('Honor di atas 20% seharusnya memblokir finalisasi.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Honor', $exception->errors()['plan'][0]);
            $this->assertStringContainsString('melebihi batas maks 20%', $exception->errors()['plan'][0]);
        }
        $this->assertTrue($plan->fresh()->isDraft());
    }

    public function test_finalize_blocked_by_pemeliharaan_over_limit(): void
    {
        $plan = $this->makePlan();
        // Pemeliharaan 30 jt (25%), buku 30 jt (25%), netral 60 jt.
        $this->makeMonthlyItem($plan, '5.1.02.03.03.0010', 'Pemeliharaan Gedung', 2500000);
        $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 2500000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 5000000);

        try {
            app(RkasPlanService::class)->finalize($plan, $this->actor->id);
            $this->fail('Pemeliharaan di atas 20% seharusnya memblokir finalisasi.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Pemeliharaan Sarpras', $exception->errors()['plan'][0]);
            $this->assertStringContainsString('melebihi batas maks 20%', $exception->errors()['plan'][0]);
        }
        $this->assertTrue($plan->fresh()->isDraft());
    }

    public function test_finalize_blocked_by_buku_modal_under_minimum(): void
    {
        $plan = $this->makePlan();
        // Buku 12 jt (10%), netral 108 jt.
        $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 1000000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 9000000);

        try {
            app(RkasPlanService::class)->finalize($plan, $this->actor->id);
            $this->fail('Buku modal di bawah 20% seharusnya memblokir finalisasi.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Penyediaan Buku (Modal)', $exception->errors()['plan'][0]);
            $this->assertStringContainsString('di bawah batas min 20%', $exception->errors()['plan'][0]);
        }
        $this->assertTrue($plan->fresh()->isDraft());
    }

    public function test_finalize_passes_when_juknis_compliant(): void
    {
        $plan = $this->makePlan();
        // Honor 12 jt (10%), pemeliharaan 12 jt (10%), buku 30 jt (25%), netral 66 jt.
        $this->makeMonthlyItem($plan, '5.1.02.02.01.0021', 'Honorarium', 1000000);
        $this->makeMonthlyItem($plan, '5.1.02.03.03.0010', 'Pemeliharaan', 1000000);
        $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 2500000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 5500000);

        $summary = app(RkasPlanJuknisMapper::class)->summary($plan->load('items'));
        $this->assertTrue($summary['passes']);
        $this->assertEqualsWithDelta(10.0, $summary['components']['honor']['percent'], 0.01);
        $this->assertEqualsWithDelta(10.0, $summary['components']['pemeliharaan']['percent'], 0.01);
        $this->assertEqualsWithDelta(25.0, $summary['components']['buku_modal']['percent'], 0.01);
        $this->assertSame(1, $summary['unmapped']['items']);

        app(RkasPlanService::class)->finalize($plan, $this->actor->id);
        $this->assertTrue($plan->fresh()->isFinal());
    }

    public function test_percent_changes_when_volume_or_price_changes(): void
    {
        $plan = $this->makePlan();
        $buku = $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 2500000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 7500000);

        $mapper = app(RkasPlanJuknisMapper::class);
        $before = $mapper->summary($plan->load('items'));
        $this->assertEqualsWithDelta(25.0, $before['components']['buku_modal']['percent'], 0.01);

        // Naikkan harga buku 2x → buku 60 jt = 50% pagu.
        app(RkasPlanItemService::class)->updateItem($buku, null, null, 5000000, $this->actor->id);
        $afterPrice = $mapper->summary($plan->fresh()->load('items'));
        $this->assertEqualsWithDelta(50.0, $afterPrice['components']['buku_modal']['percent'], 0.01);

        // Turunkan volume bulan 1 buku menjadi 0 → buku 55 jt.
        app(RkasPlanItemService::class)->updateItem($buku->fresh(), 1, 0, null, $this->actor->id);
        $afterVolume = $mapper->summary($plan->fresh()->load('items'));
        $this->assertEqualsWithDelta(55000000.0, $afterVolume['components']['buku_modal']['amount'], 0.01);
    }

    public function test_juknis_component_filled_on_copy_and_manual_add(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan();

        app(RkasPlanRecommendationService::class)->copyFromBaseYear($plan, $this->actor->id);

        $copied = RkasPlanItem::query()->where('rkas_plan_id', $plan->id)->get()->keyBy('description');
        $this->assertSame('pemeliharaan', $copied['Triplek']->juknis_component);
        $this->assertSame('buku_modal', $copied['Buku TKA']->juknis_component);
        $this->assertSame('honor', $copied['Honor Guru']->juknis_component);
        $this->assertNull($copied['Cairan']->juknis_component);

        $manual = app(RkasPlanItemService::class)->addManualItem($plan->fresh(), [
            'activity_code' => '05.08.01',
            'account_code' => '5.1.02.03.03.0010',
            'description' => 'Cat Tembok',
            'unit' => 'kaleng',
            'unit_price' => 100000,
            'volumes' => [1 => 1],
        ], $this->actor->id);
        $this->assertSame('pemeliharaan', $manual->juknis_component);
    }

    public function test_rules_are_editable_without_code_change(): void
    {
        $plan = $this->makePlan();
        // Honor 30 jt (25%): melanggar batas bawaan 20%.
        $this->makeMonthlyItem($plan, '5.1.02.02.01.0021', 'Honorarium', 2500000);
        $this->makeMonthlyItem($plan, '5.2.05.01.01.0001', 'Buku', 2500000);
        $this->makeMonthlyItem($plan, '5.1.02.01.01.0024', 'ATK', 5000000);

        $this->assertFalse(app(RkasPlanJuknisMapper::class)->summary($plan->load('items'))['passes']);

        // Longgarkan batas honor lewat tabel aturan (tanpa ubah kode).
        RkasPlanJuknisRule::query()
            ->where('component', 'honor')
            ->update(['limit_percent' => 30]);

        $summary = app(RkasPlanJuknisMapper::class)->summary($plan->fresh()->load('items'));
        $this->assertTrue($summary['passes']);
        $this->assertEqualsWithDelta(30.0, $summary['components']['honor']['limit'], 0.01);

        app(RkasPlanService::class)->finalize($plan->fresh(), $this->actor->id);
        $this->assertTrue($plan->fresh()->isFinal());
    }

    /** Master normalisasi tahun basis: pemeliharaan, buku, honor, netral. */
    private function seedNormalizedBaseYear(): void
    {
        $db = DB::connection('school');
        $items = [
            ['RAPBS-TRIPLEK', '05.08.01.', 'Pemeliharaan Prasarana', '5.1.02.03.03.0010', 'Triplek', 'lembar', '125000'],
            ['RAPBS-BUKU', '05.02.05.', 'Pengadaan buku pengayaan', '5.2.05.01.01.0001', 'Buku TKA', 'eksemplar', '319000'],
            ['RAPBS-HONOR', '05.01.01.', 'Pembayaran honorarium', '5.1.02.02.01.0021', 'Honor Guru', 'bulan', '500000'],
            ['RAPBS-CAIRAN', '06.05.09.', 'Pembelian bahan habis pakai', '5.1.02.01.01.0030', 'Cairan', 'botol', '25000'],
        ];
        foreach ($items as [$rapbsId, $activityCode, $activityName, $accountCode, $description, $unit, $price]) {
            $db->table('arkas_rkas_items')->insert([
                'fiscal_year_id' => $this->year2026->id,
                'fund_source_id' => 1,
                'source_rapbs_id' => $rapbsId,
                'activity_code' => $activityCode,
                'activity_name' => $activityName,
                'account_code' => $accountCode,
                'description' => $description,
                'amount' => 1000000,
                'payload' => json_encode([
                    'ID_RAPBS' => $rapbsId, 'ID_ANGGARAN' => 'ANG-2026',
                    'KODE_KEGIATAN' => $activityCode, 'NAMA_KEGIATAN' => $activityName,
                    'KODE_REKENING' => $accountCode, 'URAIAN' => $description, 'SATUAN' => $unit,
                    'HARGA_SATUAN' => $price, 'VOL_TW1' => '3', 'VOL_TW2' => '3', 'VOL_TW3' => '3', 'VOL_TW4' => '3',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
