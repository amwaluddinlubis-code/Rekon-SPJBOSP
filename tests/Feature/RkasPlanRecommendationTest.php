<?php

namespace Tests\Feature;

use App\Livewire\RkasPlanManager;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanRecommendationService;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RkasPlanRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2026;

    private FiscalYear $year2027;

    private FiscalYear $year2027Afirmasi;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola RkasPlanTest: database file sekolah terisolasi.
        File::deleteDirectory(storage_path('framework/testing/rkas-plan-rekomendasi'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan-rekomendasi/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN-REKOMENDASI',
            'name' => 'SMP Negeri 2 Ranto Baek',
            'address' => 'Ranto Baek',
            'desa' => 'Ranto Baek',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        FundSource::query()->create(['id' => 2, 'code' => 'AFIRMASI', 'name' => 'BOS Afirmasi']);
        $this->year2026 = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $this->year2027 = FiscalYear::query()->create(['id' => 2, 'year' => 2027, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $this->year2027Afirmasi = FiscalYear::query()->create(['id' => 3, 'year' => 2027, 'fund_source' => 'AFIRMASI', 'fund_source_id' => 2]);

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

    /**
     * Fixture normalisasi meniru baris nyata data QA SD Negeri 316
     * (tahun 2026, sumber dana 1): pagu tahun basis Rp 9.278.000.
     */
    private function seedNormalizedBaseYear(): void
    {
        $db = DB::connection('school');
        $items = [
            [
                'source_rapbs_id' => 'RAPBS-TRIPLEK',
                'activity_code' => '05.08.01.',
                'activity_name' => 'Pemeliharaan Prasarana Lahan, Bangunan dan Ruang',
                'account_code' => '5.1.02.03.03.0010',
                'description' => 'Triplek',
                'amount' => 5250000,
                'payload' => [
                    'ID_REF_SUMBER_DANA' => '1', 'ID_RAPBS' => 'RAPBS-TRIPLEK', 'ID_ANGGARAN' => 'ANG-2026',
                    'KODE_KEGIATAN' => '05.08.01.', 'NAMA_KEGIATAN' => 'Pemeliharaan Prasarana Lahan, Bangunan dan Ruang',
                    'KODE_REKENING' => '5.1.02.03.03.0010', 'URAIAN' => 'Triplek', 'SATUAN' => 'lembar',
                    'HARGA_SATUAN' => '125000', 'VOL_TW1' => '0', 'VOL_TW2' => '0', 'VOL_TW3' => '25', 'VOL_TW4' => '17',
                    'VOLUME_TOTAL' => '42', 'JUMLAH' => '5250000',
                ],
            ],
            [
                'source_rapbs_id' => 'RAPBS-BUKU',
                'activity_code' => '05.02.05.',
                'activity_name' => 'Pengadaan buku pengayaan dan referensi',
                'account_code' => '5.2.05.01.01.0001',
                'description' => 'GOALS TKA (TES KEMAMPUAN AKADEMIK) SD/MI',
                'amount' => 3828000,
                'payload' => [
                    'ID_REF_SUMBER_DANA' => '1', 'ID_RAPBS' => 'RAPBS-BUKU', 'ID_ANGGARAN' => 'ANG-2026',
                    'KODE_KEGIATAN' => '05.02.05.', 'NAMA_KEGIATAN' => 'Pengadaan buku pengayaan dan referensi',
                    'KODE_REKENING' => '5.2.05.01.01.0001', 'URAIAN' => 'GOALS TKA (TES KEMAMPUAN AKADEMIK) SD/MI', 'SATUAN' => 'eksemplar',
                    'HARGA_SATUAN' => '319000', 'VOL_TW1' => '12', 'VOL_TW2' => '0', 'VOL_TW3' => '0', 'VOL_TW4' => '0',
                    'VOLUME_TOTAL' => '12', 'JUMLAH' => '3828000',
                ],
            ],
            [
                'source_rapbs_id' => 'RAPBS-CAIRAN',
                'activity_code' => '06.05.09.',
                'activity_name' => 'Pembelian bahan habis pakai/alat penunjang kebersihan dan sanitasi sekolah',
                'account_code' => '5.1.02.01.01.0030',
                'description' => 'Cairan Pembersih Lantai-',
                'amount' => 200000,
                'payload' => [
                    'ID_REF_SUMBER_DANA' => '1', 'ID_RAPBS' => 'RAPBS-CAIRAN', 'ID_ANGGARAN' => 'ANG-2026',
                    'KODE_KEGIATAN' => '06.05.09.', 'NAMA_KEGIATAN' => 'Pembelian bahan habis pakai/alat penunjang kebersihan dan sanitasi sekolah',
                    'KODE_REKENING' => '5.1.02.01.01.0030', 'URAIAN' => 'Cairan Pembersih Lantai-', 'SATUAN' => 'botol',
                    'HARGA_SATUAN' => '25000', 'VOL_TW1' => '0', 'VOL_TW2' => '8', 'VOL_TW3' => '0', 'VOL_TW4' => '0',
                    'VOLUME_TOTAL' => '8', 'JUMLAH' => '200000',
                ],
            ],
        ];
        foreach ($items as $item) {
            $db->table('arkas_rkas_items')->insert([
                'fiscal_year_id' => $this->year2026->id,
                'fund_source_id' => 1,
                'source_rapbs_id' => $item['source_rapbs_id'],
                'activity_code' => $item['activity_code'],
                'activity_name' => $item['activity_name'],
                'account_code' => $item['account_code'],
                'description' => $item['description'],
                'amount' => $item['amount'],
                'payload' => json_encode($item['payload']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Distribusi bulanan hanya untuk Triplek: Agustus 25, November 17.
        foreach ([['PER-1', '88', '25'], ['PER-2', '91', '17']] as [$key, $periodId, $volume]) {
            $payload = json_encode([
                'id_rapbs_periode' => $key, 'id_rapbs' => 'RAPBS-TRIPLEK', 'id_periode' => $periodId,
                'volume' => $volume, 'satuan' => 'lembar', 'harga_satuan' => '125000', 'soft_delete' => '0',
            ]);
            $db->table('arkas_mirror_rapbs_periode')->insert([
                'source_key' => $key, 'payload' => $payload, 'source_hash' => md5($payload),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Realisasi BKU tahun basis: Triplek 100%, Buku 50%, Cairan tidak ada.
        foreach ([['KAS-1', 'RAPBS-TRIPLEK', 5250000], ['KAS-2', 'RAPBS-BUKU', 1914000]] as [$kasId, $rapbsId, $amount]) {
            $db->table('arkas_bku_rows')->insert([
                'fiscal_year_id' => $this->year2026->id,
                'fund_source_id' => 1,
                'source_kas_id' => $kasId,
                'category' => 'BELANJA',
                'amount' => $amount,
                'payload' => json_encode(['ID_RAPBS' => $rapbsId, 'JUMLAH' => (string) $amount, 'KATEGORI_BKU' => 'BELANJA']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function makePlan(float $percent = 10): RkasPlan
    {
        return app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 100000000,
            'price_increase_percent' => $percent,
            'title' => 'Rencana 2027',
        ], $this->actor->id);
    }

    public function test_copy_from_normalized_base_year_matches_base_pagu_and_hierarchy(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan(0);

        $result = app(RkasPlanRecommendationService::class)->copyFromBaseYear($plan, $this->actor->id);

        $this->assertSame(RkasPlanRecommendationService::SOURCE_NORMALIZED, $result['source']);
        $this->assertSame(2026, $result['base_year']);
        $this->assertSame(3, $result['items']);
        // Total salinan tanpa faktor kenaikan = pagu tahun basis.
        $this->assertEqualsWithDelta(9278000.0, $result['total'], 0.01);
        $this->assertSame(1, $result['zero_absorption']);
        $this->assertSame($this->year2026->id, $plan->fresh()->base_fiscal_year_id);
        $this->assertSame('ANG-2026', $plan->fresh()->base_revision_id);

        $items = $plan->items()->orderBy('sort_order')->get()->keyBy('source_rapbs_id');

        $triplek = $items['RAPBS-TRIPLEK'];
        $this->assertSame('05', $triplek->program_code);
        $this->assertSame('05.08', $triplek->sub_program_code);
        $this->assertSame('05.08.01', $triplek->activity_code);
        $this->assertSame('5.1.02.03.03.0010', $triplek->account_code);
        $this->assertSame('lembar', $triplek->unit);
        $this->assertEqualsWithDelta(125000.0, (float) $triplek->source_unit_price, 0.01);
        // Distribusi bulanan dari rapbs_periode: Agustus 25, November 17.
        $this->assertEqualsWithDelta(25.0, $triplek->monthVolume(8), 0.001);
        $this->assertEqualsWithDelta(17.0, $triplek->monthVolume(11), 0.001);
        $this->assertEqualsWithDelta(0.0, $triplek->monthVolume(1), 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $triplek->absorption_percent, 0.01);
        $this->assertFalse($triplek->isZeroAbsorption());

        $buku = $items['RAPBS-BUKU'];
        // Tanpa rincian bulanan: VOL_TW1=12 dibagi rata 4/4/4.
        $this->assertEqualsWithDelta(4.0, $buku->monthVolume(1), 0.001);
        $this->assertEqualsWithDelta(4.0, $buku->monthVolume(2), 0.001);
        $this->assertEqualsWithDelta(4.0, $buku->monthVolume(3), 0.001);
        $this->assertEqualsWithDelta(50.0, (float) $buku->absorption_percent, 0.01);

        $cairan = $items['RAPBS-CAIRAN'];
        // VOL_TW2=8 dibagi rata dengan sisa pembulatan di bulan ketiga.
        $this->assertEqualsWithDelta(2.67, $cairan->monthVolume(4), 0.001);
        $this->assertEqualsWithDelta(2.67, $cairan->monthVolume(5), 0.001);
        $this->assertEqualsWithDelta(2.66, $cairan->monthVolume(6), 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $cairan->absorption_percent, 0.01);
        $this->assertTrue($cairan->isZeroAbsorption());

        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'copy_recommendation',
        ], 'school');
    }

    public function test_copy_applies_plan_price_increase_and_recopy_replaces(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan(10);
        $service = app(RkasPlanRecommendationService::class);

        $result = $service->copyFromBaseYear($plan, $this->actor->id);
        // 42×137.500 + 12×350.900 + 8×27.500 = 10.205.800.
        $this->assertEqualsWithDelta(10205800.0, $result['total'], 0.01);
        $triplek = $plan->items()->where('source_rapbs_id', 'RAPBS-TRIPLEK')->first();
        $this->assertEqualsWithDelta(137500.0, (float) $triplek->unit_price, 0.01);
        $this->assertEqualsWithDelta(125000.0, (float) $triplek->source_unit_price, 0.01);

        // Item manual tidak disentuh salinan ulang; item tahun lalu diganti, tidak dobel.
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $plan->id, 'description' => 'Item manual', 'unit' => 'paket',
            'unit_price' => 1000, 'vol_b01' => 1, 'source' => 'manual',
        ]);
        $service->copyFromBaseYear($plan->fresh(), $this->actor->id);
        $this->assertSame(4, $plan->items()->count());
        $this->assertSame(3, $plan->items()->where('source', 'tahun_lalu')->count());
        $this->assertSame(1, $plan->items()->where('source', 'manual')->count());
    }

    public function test_price_increase_preview_and_apply_only_touches_copied_items(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan(10);
        $service = app(RkasPlanRecommendationService::class);
        $service->copyFromBaseYear($plan, $this->actor->id);
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $plan->id, 'description' => 'Item manual', 'unit' => 'paket',
            'unit_price' => 1000, 'vol_b01' => 2, 'source' => 'manual',
        ]);

        $preview = $service->previewPriceIncrease($plan->fresh(), 20);
        $this->assertEqualsWithDelta(10205800.0, $preview['before'], 0.01);
        // 42×150.000 + 12×382.800 + 8×30.000 = 11.133.600.
        $this->assertEqualsWithDelta(11133600.0, $preview['after'], 0.01);
        $this->assertSame(3, $preview['items']);
        // Pratinjau tidak mengubah data.
        $this->assertEqualsWithDelta(137500.0, (float) $plan->items()->where('source_rapbs_id', 'RAPBS-TRIPLEK')->value('unit_price'), 0.01);

        $service->applyPriceIncrease($plan->fresh(), 20, $this->actor->id);
        $this->assertEqualsWithDelta(150000.0, (float) $plan->items()->where('source_rapbs_id', 'RAPBS-TRIPLEK')->value('unit_price'), 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $plan->items()->where('source', 'manual')->value('unit_price'), 0.01);
        $this->assertEqualsWithDelta(20.0, (float) $plan->fresh()->price_increase_percent, 0.01);
        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'price_increase',
        ], 'school');
    }

    public function test_copy_falls_back_to_revision_filtered_mirror_snapshot(): void
    {
        $db = DB::connection('school');
        $anggaran = json_encode([
            'id_anggaran' => 'ANG-MIRROR', 'id_ref_sumber_dana' => '1', 'jumlah' => '3080000',
            'tahun_anggaran' => '2026', 'is_approve' => '1', 'is_aktif' => '1', 'soft_delete' => '0',
            'last_update' => '2026-02-01 10:00:00', 'create_date' => '2026-01-15 10:00:00',
        ]);
        $db->table('arkas_mirror_anggaran')->insert([
            'source_key' => 'ANG-MIRROR', 'payload' => $anggaran, 'source_hash' => md5($anggaran),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Revisi lama dengan baris yang sama: tidak boleh ikut terjumlah.
        $anggaranLama = json_encode([
            'id_anggaran' => 'ANG-LAMA', 'id_ref_sumber_dana' => '1', 'jumlah' => '999000000',
            'tahun_anggaran' => '2026', 'is_approve' => '0', 'is_aktif' => '0', 'soft_delete' => '0',
            'last_update' => '2026-01-01 10:00:00', 'create_date' => '2025-12-01 10:00:00',
        ]);
        $db->table('arkas_mirror_anggaran')->insert([
            'source_key' => 'ANG-LAMA', 'payload' => $anggaranLama, 'source_hash' => md5($anggaranLama),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $rapbsBaru = json_encode([
            'id_rapbs' => 'RAPBS-MIRROR', 'id_anggaran' => 'ANG-MIRROR', 'id_ref_kode' => 'REF-1',
            'kode_rekening' => '5.1.02.02.01.0063', 'uraian' => 'Biaya Paket Data', 'volume' => '28',
            'satuan' => 'paket', 'harga_satuan' => '110000', 'jumlah' => '3080000', 'soft_delete' => '0',
        ]);
        $db->table('arkas_mirror_rapbs')->insert([
            'source_key' => 'RAPBS-MIRROR', 'payload' => $rapbsBaru, 'source_hash' => md5($rapbsBaru),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $rapbsLama = json_encode([
            'id_rapbs' => 'RAPBS-LAMA', 'id_anggaran' => 'ANG-LAMA', 'id_ref_kode' => 'REF-1',
            'kode_rekening' => '5.1.02.02.01.0063', 'uraian' => 'Biaya Paket Data', 'volume' => '999',
            'satuan' => 'paket', 'harga_satuan' => '1000000', 'jumlah' => '999000000', 'soft_delete' => '0',
        ]);
        $db->table('arkas_mirror_rapbs')->insert([
            'source_key' => 'RAPBS-LAMA', 'payload' => $rapbsLama, 'source_hash' => md5($rapbsLama),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $periode = json_encode([
            'id_rapbs_periode' => 'PER-MIRROR', 'id_rapbs' => 'RAPBS-MIRROR', 'id_periode' => '91',
            'volume' => '2', 'satuan' => 'paket', 'harga_satuan' => '110000', 'jumlah' => '220000', 'soft_delete' => '0',
        ]);
        $db->table('arkas_mirror_rapbs_periode')->insert([
            'source_key' => 'PER-MIRROR', 'payload' => $periode, 'source_hash' => md5($periode),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $plan = $this->makePlan(0);
        $result = app(RkasPlanRecommendationService::class)->copyFromBaseYear($plan, $this->actor->id);

        $this->assertSame(RkasPlanRecommendationService::SOURCE_MIRROR, $result['source']);
        $this->assertSame(1, $result['items']);
        // Hanya revisi terakhir: 2 × 110.000 (distribusi periode), bukan 999 jt revisi lama.
        $this->assertEqualsWithDelta(220000.0, $result['total'], 0.01);
        $this->assertSame('ANG-MIRROR', $plan->fresh()->base_revision_id);

        $item = $plan->items()->first();
        $this->assertSame('Biaya Paket Data', $item->description);
        $this->assertEqualsWithDelta(2.0, $item->monthVolume(11), 0.001);
        // Tidak ada realisasi kas sama sekali: serapan tidak tersedia (null), bukan 0.
        $this->assertNull($item->absorption_percent);
        $this->assertFalse($item->isZeroAbsorption());
    }

    public function test_copy_is_rejected_without_base_year_data(): void
    {
        $plan = app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027Afirmasi->id,
            'pagu' => 40000000,
        ], $this->actor->id);

        $this->expectException(ValidationException::class);
        app(RkasPlanRecommendationService::class)->copyFromBaseYear($plan, $this->actor->id);
    }

    public function test_copy_and_increase_are_rejected_for_final_plan(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan(0);
        $service = app(RkasPlanRecommendationService::class);
        $service->copyFromBaseYear($plan, $this->actor->id);

        // Seimbangkan manual agar bisa difinalkan: dua item rata
        // 750.000 + 250.000 per bulan pada pagu 12.000.000 (buku
        // modal 25% agar lulus juknis min 20%).
        $plans = app(RkasPlanService::class);
        $balanced = $plans->create(['fiscal_year_id' => $this->year2027->id, 'pagu' => 12000000], $this->actor->id);
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $balanced->id, 'account_code' => '5.1.02.01.01.0024', 'description' => 'Rata', 'unit' => 'paket', 'unit_price' => 750000,
            'vol_b01' => 1, 'vol_b02' => 1, 'vol_b03' => 1, 'vol_b04' => 1, 'vol_b05' => 1, 'vol_b06' => 1,
            'vol_b07' => 1, 'vol_b08' => 1, 'vol_b09' => 1, 'vol_b10' => 1, 'vol_b11' => 1, 'vol_b12' => 1,
            'source' => 'manual',
        ]);
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $balanced->id, 'account_code' => '5.2.05.01.01.0001', 'description' => 'Buku', 'unit' => 'eksemplar', 'unit_price' => 250000,
            'vol_b01' => 1, 'vol_b02' => 1, 'vol_b03' => 1, 'vol_b04' => 1, 'vol_b05' => 1, 'vol_b06' => 1,
            'vol_b07' => 1, 'vol_b08' => 1, 'vol_b09' => 1, 'vol_b10' => 1, 'vol_b11' => 1, 'vol_b12' => 1,
            'source' => 'manual',
        ]);
        $plans->finalize($balanced, $this->actor->id);

        try {
            $service->copyFromBaseYear($balanced->fresh(), $this->actor->id);
            $this->fail('Salinan ke rencana final seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue($balanced->fresh()->isFinal());
        }

        $this->expectException(ValidationException::class);
        $service->applyPriceIncrease($balanced->fresh(), 5, $this->actor->id);
    }

    public function test_livewire_copy_recommendation_and_increase_flow(): void
    {
        $this->seedNormalizedBaseYear();
        $plan = $this->makePlan(10);

        Livewire::test(RkasPlanManager::class)
            ->set('fiscalYearId', $this->year2027->id)
            ->call('copyRecommendation', $plan->id)
            ->assertHasNoErrors();

        $this->assertSame(3, $plan->items()->count());

        Livewire::test(RkasPlanManager::class)
            ->set('fiscalYearId', $this->year2027->id)
            ->call('startIncrease', $plan->id)
            ->set('increasePercent', '20')
            ->call('previewIncrease')
            ->assertSet('increasePreview.items', 3)
            ->call('applyIncrease')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(150000.0, (float) $plan->items()->where('source_rapbs_id', 'RAPBS-TRIPLEK')->value('unit_price'), 0.01);
    }
}
