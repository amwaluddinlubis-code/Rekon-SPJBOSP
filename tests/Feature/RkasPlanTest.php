<?php

namespace Tests\Feature;

use App\Livewire\RkasPlanManager;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RkasPlanTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2026;

    private FiscalYear $year2027;

    private FiscalYear $year2027Afirmasi;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola RpdDisbursementTest: database file sekolah terisolasi
        // agar aktivasi koneksi school di tengah test tidak berpindah
        // ke database sekolah lain.
        File::deleteDirectory(storage_path('framework/testing/rkas-plan'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN',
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

    public function test_create_plan_stores_draft_with_base_year_and_audit(): void
    {
        $plan = app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 276390000,
            'price_increase_percent' => 5,
            'title' => 'Rencana RKAS 2027',
        ], $this->actor->id);

        $this->assertSame(RkasPlan::STATUS_DRAFT, $plan->status);
        $this->assertSame($this->year2026->id, $plan->base_fiscal_year_id);
        $this->assertSame(1, $plan->fund_source_id);
        $this->assertEqualsWithDelta(69097500.0, $plan->quarterTarget(), 0.01);
        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'create',
        ], 'school');
    }

    public function test_pagu_not_divisible_by_four_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 276390001,
        ], $this->actor->id);
    }

    public function test_plans_are_isolated_per_year_and_fund_source(): void
    {
        $service = app(RkasPlanService::class);
        $service->create(['fiscal_year_id' => $this->year2027->id, 'pagu' => 100000000, 'title' => 'Reguler 2027'], $this->actor->id);
        $service->create(['fiscal_year_id' => $this->year2027Afirmasi->id, 'pagu' => 40000000, 'title' => 'Afirmasi 2027'], $this->actor->id);
        $service->create(['fiscal_year_id' => $this->year2026->id, 'pagu' => 80000000, 'title' => 'Reguler 2026'], $this->actor->id);

        $reguler2027 = $service->plansFor($this->year2027->id, 1);
        $this->assertCount(1, $reguler2027);
        $this->assertSame('Reguler 2027', $reguler2027->first()->title);

        $afirmasi2027 = $service->plansFor($this->year2027Afirmasi->id, 2);
        $this->assertCount(1, $afirmasi2027);
        $this->assertSame('Afirmasi 2027', $afirmasi2027->first()->title);
    }

    public function test_update_and_delete_only_for_draft(): void
    {
        $service = app(RkasPlanService::class);
        $plan = $service->create(['fiscal_year_id' => $this->year2027->id, 'pagu' => 100000000], $this->actor->id);

        $service->update($plan, ['pagu' => 120000000, 'title' => 'Diubah'], $this->actor->id);
        $this->assertEqualsWithDelta(120000000.0, (float) $plan->fresh()->pagu, 0.01);

        $service->delete($plan, $this->actor->id);
        $this->assertDatabaseMissing('rkas_plans', ['id' => $plan->id], 'school');
    }

    public function test_finalize_requires_balanced_quarters_and_locks_plan(): void
    {
        $service = app(RkasPlanService::class);
        $plan = $service->create(['fiscal_year_id' => $this->year2027->id, 'pagu' => 120000000], $this->actor->id);

        try {
            $service->finalize($plan, $this->actor->id);
            $this->fail('Finalisasi tanpa item seimbang seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue($plan->fresh()->isDraft());
        }

        // Dua item: 10.000.000 per bulan x 3 bulan = 30.000.000 per
        // triwulan, tepat sama dengan target Pagu/4. Buku modal
        // 30 jt (25% pagu) agar lulus juknis min 20%.
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $plan->id,
            'account_code' => '5.1.02.01.01.0024',
            'description' => 'ATK',
            'unit' => 'paket',
            'unit_price' => 7500000,
            'vol_b01' => 1, 'vol_b02' => 1, 'vol_b03' => 1, 'vol_b04' => 1,
            'vol_b05' => 1, 'vol_b06' => 1, 'vol_b07' => 1, 'vol_b08' => 1,
            'vol_b09' => 1, 'vol_b10' => 1, 'vol_b11' => 1, 'vol_b12' => 1,
            'source' => 'manual',
        ]);
        RkasPlanItem::query()->create([
            'rkas_plan_id' => $plan->id,
            'account_code' => '5.2.05.01.01.0001',
            'description' => 'Buku Perpustakaan',
            'unit' => 'eksemplar',
            'unit_price' => 2500000,
            'vol_b01' => 1, 'vol_b02' => 1, 'vol_b03' => 1, 'vol_b04' => 1,
            'vol_b05' => 1, 'vol_b06' => 1, 'vol_b07' => 1, 'vol_b08' => 1,
            'vol_b09' => 1, 'vol_b10' => 1, 'vol_b11' => 1, 'vol_b12' => 1,
            'source' => 'manual',
        ]);

        $service->finalize($plan, $this->actor->id);
        $this->assertTrue($plan->fresh()->isFinal());
        $this->assertNotNull($plan->fresh()->finalized_at);

        try {
            $service->update($plan->fresh(), ['pagu' => 120000000], $this->actor->id);
            $this->fail('Rencana final seharusnya terkunci dari perubahan.');
        } catch (ValidationException) {
            $this->assertTrue($plan->fresh()->isFinal());
        }

        $service->reopen($plan->fresh(), $this->actor->id);
        $this->assertTrue($plan->fresh()->isDraft());
        $this->assertNull($plan->fresh()->finalized_at);
    }

    public function test_only_one_final_plan_per_year_and_fund_source(): void
    {
        $service = app(RkasPlanService::class);
        $makeBalanced = function (string $title) use ($service): RkasPlan {
            $plan = $service->create(['fiscal_year_id' => $this->year2027->id, 'pagu' => 4000000, 'title' => $title], $this->actor->id);
            RkasPlanItem::query()->create([
                'rkas_plan_id' => $plan->id,
                'account_code' => '5.1.02.01.01.0024',
                'description' => 'Item',
                'unit' => 'paket',
                'unit_price' => 750000,
                'vol_b01' => 1, 'vol_b04' => 1, 'vol_b07' => 1, 'vol_b10' => 1,
                'source' => 'manual',
            ]);
            // Buku modal 1 jt (25% pagu) agar lulus juknis min 20%.
            RkasPlanItem::query()->create([
                'rkas_plan_id' => $plan->id,
                'account_code' => '5.2.05.01.01.0001',
                'description' => 'Buku',
                'unit' => 'eksemplar',
                'unit_price' => 250000,
                'vol_b01' => 1, 'vol_b04' => 1, 'vol_b07' => 1, 'vol_b10' => 1,
                'source' => 'manual',
            ]);

            return $plan;
        };

        $first = $makeBalanced('Pertama');
        $second = $makeBalanced('Kedua');
        $service->finalize($first, $this->actor->id);

        $this->expectException(ValidationException::class);
        $service->finalize($second, $this->actor->id);
    }

    public function test_livewire_manager_creates_plan_and_rejects_bad_pagu(): void
    {
        Livewire::test(RkasPlanManager::class)
            ->set('fiscalYearId', $this->year2027->id)
            ->set('pagu', '276.390.001')
            ->call('save')
            ->assertHasErrors('pagu');

        Livewire::test(RkasPlanManager::class)
            ->set('fiscalYearId', $this->year2027->id)
            ->set('pagu', '276.390.000')
            ->set('title', 'Dari Livewire')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('rkas_plans', [
            'fiscal_year_id' => $this->year2027->id,
            'title' => 'Dari Livewire',
            'status' => 'draft',
        ], 'school');
    }

    public function test_index_page_renders(): void
    {
        $this->get(route('rkas-plan.index'))
            ->assertOk()
            ->assertSee('Perencanaan RKAS');
    }
}
