<?php

namespace Tests\Feature;

use App\Livewire\RkasPlanEditor;
use App\Livewire\RkasPlanManager;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use App\Models\User;
use App\Services\RkasPlanBalancerService;
use App\Services\RkasPlanItemService;
use App\Services\RkasPlanService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RkasPlanEditorTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $year2026;

    private FiscalYear $year2027;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola RkasPlanTest: database file sekolah terisolasi.
        File::deleteDirectory(storage_path('framework/testing/rkas-plan-editor'));
        config()->set('spj.databases_root', storage_path('framework/testing/rkas-plan-editor/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RKAS-PLAN-EDITOR',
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
            'title' => 'Rencana Editor',
        ], $this->actor->id);
    }

    private function makeItem(RkasPlan $plan, string $description, float $price, array $volumes, ?string $accountCode = null): RkasPlanItem
    {
        $attributes = [
            'rkas_plan_id' => $plan->id,
            'program_code' => '05',
            'program_name' => 'Program Pengelolaan Pendidikan',
            'sub_program_code' => '05.08',
            'sub_program_name' => 'Sub Program Sarana',
            'activity_code' => '05.08.01',
            'activity_name' => 'Pemeliharaan Prasarana',
            'account_code' => $accountCode ?? '5.1.02.01.01.0024',
            'account_name' => 'Belanja ATK',
            'description' => $description,
            'unit' => 'paket',
            'unit_price' => $price,
            'source' => 'manual',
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

    public function test_update_volume_changes_quarter_accumulation(): void
    {
        $plan = $this->makePlan();
        $item = $this->makeItem($plan, 'ATK', 1000000, [1 => 10]);

        $this->assertEqualsWithDelta(10000000.0, $plan->fresh()->load('items')->quarterTotals()[1], 0.01);

        app(RkasPlanItemService::class)->updateItem($item, 4, 5, null, $this->actor->id);

        $totals = $plan->fresh()->load('items')->quarterTotals();
        $this->assertEqualsWithDelta(10000000.0, $totals[1], 0.01);
        $this->assertEqualsWithDelta(5000000.0, $totals[2], 0.01);

        app(RkasPlanItemService::class)->updateItem($item->fresh(), null, null, 2000000, $this->actor->id);
        $totals = $plan->fresh()->load('items')->quarterTotals();
        $this->assertEqualsWithDelta(20000000.0, $totals[1], 0.01);
        $this->assertEqualsWithDelta(10000000.0, $totals[2], 0.01);

        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'item_update',
        ], 'school');
    }

    public function test_add_and_delete_manual_item_with_master(): void
    {
        $this->seedMasterBaseYear();
        $plan = $this->makePlan();
        $service = app(RkasPlanItemService::class);

        $item = $service->addManualItem($plan, [
            'activity_code' => '05.08.01',
            'account_code' => '5.1.02.03.03.0010',
            'description' => 'Cat Tembok',
            'unit' => 'kaleng',
            'unit_price' => 500000,
            'volumes' => [1 => 2, 4 => 2, 7 => 2, 10 => 2],
        ], $this->actor->id);

        $this->assertSame('manual', $item->source);
        $this->assertSame('05', $item->program_code);
        $this->assertSame('05.08', $item->sub_program_code);
        $this->assertEqualsWithDelta(4000000.0, $item->totalAmount(), 0.01);

        try {
            $service->addManualItem($plan, [
                'activity_code' => '99.99.99',
                'account_code' => '5.1.02.03.03.0010',
                'description' => 'Tidak Sah',
                'unit' => 'paket',
                'unit_price' => 1000,
                'volumes' => [],
            ], $this->actor->id);
            $this->fail('Kegiatan di luar master seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertSame(1, $plan->items()->count());
        }

        $service->deleteItem($item, $this->actor->id);
        $this->assertDatabaseMissing('rkas_plan_items', ['id' => $item->id], 'school');
    }

    public function test_move_suggestion_and_apply_keeps_item_total(): void
    {
        $plan = $this->makePlan();
        $this->makeItem($plan, 'Item A', 1000000, [1 => 40]);          // TW1 40 jt
        $movable = $this->makeItem($plan, 'Item E', 1000000, [2 => 10]); // TW1 +10 jt → 50 jt (lebih 20)
        $this->makeItem($plan, 'Item B', 1000000, [4 => 20]);          // TW2 20 jt (kurang 10)
        $this->makeItem($plan, 'Item C', 1000000, [7 => 30]);          // TW3 pas
        $this->makeItem($plan, 'Item D', 1000000, [10 => 30]);         // TW4 pas

        $balancer = app(RkasPlanBalancerService::class);
        $suggestion = $balancer->suggestMove($plan->fresh()->load('items'), 1, 2);

        $this->assertNotNull($suggestion);
        $this->assertSame($movable->id, $suggestion['item_id']);
        $this->assertEqualsWithDelta(10000000.0, $suggestion['amount'], 0.01);
        $this->assertEqualsWithDelta(40000000.0, $suggestion['quarters_after'][1], 0.01);
        $this->assertEqualsWithDelta(30000000.0, $suggestion['quarters_after'][2], 0.01);

        $totalBefore = $movable->totalAmount();
        $balancer->applyMove($plan->fresh(), $movable->id, 1, 2, $this->actor->id);

        $moved = $movable->fresh();
        $this->assertEqualsWithDelta($totalBefore, $moved->totalAmount(), 0.01);
        $this->assertEqualsWithDelta(0.0, $moved->monthVolume(2), 0.01);
        $this->assertEqualsWithDelta(10.0, $moved->monthVolume(5), 0.01);

        $totals = $plan->fresh()->load('items')->quarterTotals();
        $this->assertEqualsWithDelta(40000000.0, $totals[1], 0.01);
        $this->assertEqualsWithDelta(30000000.0, $totals[2], 0.01);

        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'item_move',
        ], 'school');
    }

    public function test_split_suggestion_and_apply_keeps_item_total_and_balances(): void
    {
        $plan = $this->makePlan();
        $big = $this->makeItem($plan, 'Item A', 1000000, [1 => 40]); // TW1 40 jt (lebih 10)
        $this->makeItem($plan, 'Item B', 1000000, [4 => 20]);       // TW2 20 jt (kurang 10)
        $this->makeItem($plan, 'Item C', 1000000, [7 => 30]);
        $this->makeItem($plan, 'Item D', 1000000, [10 => 30]);

        $balancer = app(RkasPlanBalancerService::class);
        $suggestion = $balancer->suggestSplit($plan->fresh()->load('items'), 1, 2);

        $this->assertNotNull($suggestion);
        $this->assertSame($big->id, $suggestion['item_id']);
        $this->assertEqualsWithDelta(10.0, $suggestion['volume'], 0.01);
        $this->assertEqualsWithDelta(10000000.0, $suggestion['amount'], 0.01);

        $totalBefore = $big->totalAmount();
        $balancer->applySplit($plan->fresh(), $big->id, 1, 2, $this->actor->id);

        $split = $big->fresh();
        $this->assertEqualsWithDelta($totalBefore, $split->totalAmount(), 0.01);
        $this->assertEqualsWithDelta(30.0, $split->monthVolume(1), 0.01);
        $this->assertEqualsWithDelta(10.0, $split->monthVolume(4), 0.01);
        $this->assertTrue($plan->fresh()->load('items')->quartersBalanced());

        $this->assertDatabaseHas('operational_audit_logs', [
            'entity_type' => 'rkas_plan',
            'entity_id' => (string) $plan->id,
            'action' => 'item_split',
        ], 'school');
    }

    public function test_split_rounds_volume_to_two_decimals(): void
    {
        $plan = app(RkasPlanService::class)->create([
            'fiscal_year_id' => $this->year2027->id,
            'pagu' => 400000,
        ], $this->actor->id);
        $item = $this->makeItem($plan, 'Item Pecah', 30000, [1 => 10]); // TW1 300.000, target 100.000

        $balancer = app(RkasPlanBalancerService::class);
        $suggestion = $balancer->suggestSplit($plan->fresh()->load('items'), 1, 2);

        $this->assertNotNull($suggestion);
        $this->assertEqualsWithDelta(3.33, $suggestion['volume'], 0.001);
        $this->assertEqualsWithDelta(99900.0, $suggestion['amount'], 0.01);

        $totalBefore = $item->totalAmount();
        $balancer->applySplit($plan->fresh(), $item->id, 1, 2, $this->actor->id);

        $split = $item->fresh();
        $this->assertEqualsWithDelta($totalBefore, $split->totalAmount(), 0.01);
        $this->assertEqualsWithDelta(6.67, $split->monthVolume(1), 0.001);
        $this->assertEqualsWithDelta(3.33, $split->monthVolume(4), 0.001);
    }

    public function test_finalize_rejects_unbalanced_and_incomplete(): void
    {
        $service = app(RkasPlanService::class);
        $plan = $this->makePlan();

        // Tanpa item: kelengkapan menolak.
        try {
            $service->finalize($plan, $this->actor->id);
            $this->fail('Rencana tanpa item seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('belum lengkap', $exception->errors()['plan'][0]);
        }

        // Item tanpa rekening: kelengkapan menolak walau seimbang.
        $incomplete = RkasPlanItem::query()->create([
            'rkas_plan_id' => $plan->id,
            'description' => 'Tanpa Rekening',
            'unit' => 'paket',
            'unit_price' => 1000000,
            'vol_b01' => 30, 'vol_b04' => 30, 'vol_b07' => 30, 'vol_b10' => 30,
            'source' => 'manual',
        ]);
        try {
            $service->finalize($plan->fresh(), $this->actor->id);
            $this->fail('Item tanpa rekening seharusnya menolak finalisasi.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('rekening', $exception->errors()['plan'][0]);
        }

        // Lengkap tetapi tidak seimbang: kesamaan triwulan menolak.
        $incomplete->update(['account_code' => '5.1.02.01.01.0024', 'vol_b01' => 31]);
        try {
            $service->finalize($plan->fresh(), $this->actor->id);
            $this->fail('Akumulasi tidak seimbang seharusnya menolak finalisasi.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('belum sama', $exception->errors()['plan'][0]);
        }

        // Seimbang + buku modal 100% (lulus juknis min 20%): final.
        $incomplete->update(['vol_b01' => 30, 'account_code' => '5.2.05.01.01.0001']);
        $service->finalize($plan->fresh(), $this->actor->id);
        $this->assertTrue($plan->fresh()->isFinal());
    }

    public function test_final_plan_is_locked_from_item_changes(): void
    {
        $this->seedMasterBaseYear();
        $plan = $this->makePlan();
        $item = $this->makeItem($plan, 'Item Final', 1000000, [1 => 30, 4 => 30, 7 => 30, 10 => 30], '5.2.05.01.01.0001');
        app(RkasPlanService::class)->finalize($plan, $this->actor->id);

        $items = app(RkasPlanItemService::class);
        $balancer = app(RkasPlanBalancerService::class);

        foreach ([
            fn () => $items->updateItem($item->fresh(), 1, 1, null, $this->actor->id),
            fn () => $items->deleteItem($item->fresh(), $this->actor->id),
            fn () => $items->addManualItem($plan->fresh(), [
                'activity_code' => '05.08.01',
                'account_code' => '5.1.02.03.03.0010',
                'description' => 'Baru',
                'unit' => 'paket',
                'unit_price' => 1000,
                'volumes' => [],
            ], $this->actor->id),
            fn () => $balancer->applyMove($plan->fresh(), $item->id, 1, 2, $this->actor->id),
            fn () => $balancer->applySplit($plan->fresh(), $item->id, 1, 2, $this->actor->id),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Rencana final seharusnya terkunci dari perubahan item.');
            } catch (ValidationException) {
                $this->assertTrue($plan->fresh()->isFinal());
            }
        }

        app(RkasPlanService::class)->reopen($plan->fresh(), $this->actor->id);
        $items->updateItem($item->fresh(), 1, 29, null, $this->actor->id);
        $this->assertEqualsWithDelta(29.0, $item->fresh()->monthVolume(1), 0.01);
    }

    public function test_livewire_editor_flow(): void
    {
        $this->seedMasterBaseYear();
        $plan = $this->makePlan();
        $big = $this->makeItem($plan, 'Item A', 1000000, [1 => 40]);
        $this->makeItem($plan, 'Item B', 1000000, [4 => 20]);
        // Item C buku modal 30 jt (25% pagu) agar finalisasi lulus juknis.
        $this->makeItem($plan, 'Item C', 1000000, [7 => 30], '5.2.05.01.01.0001');
        $this->makeItem($plan, 'Item D', 1000000, [10 => 30]);

        // Manager membuka editor.
        Livewire::test(RkasPlanManager::class)
            ->call('openEditor', $plan->id)
            ->assertSet('editorPlanId', $plan->id);

        $editor = Livewire::test(RkasPlanEditor::class, ['planId' => $plan->id]);

        // Edit volume lewat komponen mengubah akumulasi.
        $editor->set('volumes.'.$big->id.'.1', '35');
        $this->assertEqualsWithDelta(35.0, $big->fresh()->monthVolume(1), 0.01);

        // Edit harga lewat komponen.
        $editor->set('prices.'.$big->id, '2.000.000');
        $this->assertEqualsWithDelta(2000000.0, (float) $big->fresh()->unit_price, 0.01);

        // Kembalikan ke kondisi saran pecah: harga 1 jt, vol b01 40.
        $editor->set('prices.'.$big->id, '1.000.000');
        $editor->set('volumes.'.$big->id.'.1', '40');

        // Terapkan saran pecah lewat komponen → seimbang.
        $editor->set('balanceFrom', 1)
            ->set('balanceTo', 2)
            ->call('applySplitSuggestion');
        $this->assertTrue($plan->fresh()->load('items')->quartersBalanced());

        // Tambah item manual lewat komponen (volume 0 agar tetap seimbang).
        $editor->set('newActivityCode', '05.08.01')
            ->set('newAccountCode', '5.1.02.03.03.0010')
            ->set('newDescription', 'Item Dari Editor')
            ->set('newUnit', 'paket')
            ->set('newUnitPrice', '100.000')
            ->call('addItem')
            ->assertHasNoErrors();
        $this->assertDatabaseHas('rkas_plan_items', [
            'rkas_plan_id' => $plan->id,
            'description' => 'Item Dari Editor',
            'source' => 'manual',
        ], 'school');

        // Finalkan lewat komponen.
        $editor->call('finalize');
        $this->assertTrue($plan->fresh()->isFinal());

        // Editor terkunci: edit volume ditolak (nilai tidak berubah).
        $editor->set('volumes.'.$big->id.'.1', '99');
        $this->assertEqualsWithDelta(30.0, $big->fresh()->monthVolume(1), 0.01);

        // Buka kembali lalu hapus item manual.
        $editor->call('reopen');
        $this->assertTrue($plan->fresh()->isDraft());
        $manual = RkasPlanItem::query()->where('description', 'Item Dari Editor')->firstOrFail();
        $editor->call('deleteItem', $manual->id);
        $this->assertDatabaseMissing('rkas_plan_items', ['id' => $manual->id], 'school');
    }
}
