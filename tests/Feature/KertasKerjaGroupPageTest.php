<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use App\Services\KertasKerjaAccountGroups;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Halaman Kelola Sub Kertas Kerja versi helper crud_bantu()
 * (controller biasa + tabel/modal), menggantikan komponen
 * Livewire KertasKerjaGroupManager.
 */
class KertasKerjaGroupPageTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola WebRouteSmokeTest: request HTTP mengaktifkan koneksi
        // file via provisioning, jadi fixture memakai database file
        // terisolasi (bukan :memory:).
        File::deleteDirectory(storage_path('framework/testing/kk-group-page'));
        config()->set('spj.databases_root', storage_path('framework/testing/kk-group-page/school-dbs'));
        DB::purge('school');

        $this->school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-KK',
            'name' => 'SD NEGERI 316 RANTO PANJANG',
        ]);
        app(SchoolDatabaseManager::class)->provision($this->school);

        $this->withoutMiddleware();
        $this->withViewErrors([]);
        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $this->school->id]));
    }

    protected function tearDown(): void
    {
        DB::purge('school');
        parent::tearDown();
    }

    private function sesi(): array
    {
        return ['active_school_id' => $this->school->id];
    }

    private function definitions()
    {
        return DB::connection('school')->table('account_hierarchies')->whereNotNull('group_key');
    }

    private function payload(array $ubah = []): array
    {
        return array_merge([
            'parent_code' => '5.1.02.02',
            'group_key' => 'transportasi',
            'account_name' => 'Belanja Transportasi',
            'match_keywords' => 'transportasi,bensin',
            'match_codes' => '',
            'sort_order' => 6,
            'check_order' => 6,
        ], $ubah);
    }

    public function test_page_renders_helper_table_and_seeds_defaults(): void
    {
        $response = $this->withSession($this->sesi())->get(route('spj.periodic-reports.kk-groups'));

        $response->assertOk();
        $response->assertSee('sub-kk-modal'); // modal form dari crud_bantu()
        $response->assertSee('Belanja Konsumsi / Makan Minum');
        $response->assertSee('Belanja Honor');
        $this->assertSame(9, $this->definitions()->count());
    }

    public function test_store_creates_and_updates_via_ajax(): void
    {
        $response = $this->withSession($this->sesi())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload());
        $response->assertOk()->assertJson(['ok' => true]);

        $row = $this->definitions()->where('account_code', '5.1.02.02#transportasi')->first();
        $this->assertNotNull($row);
        $this->assertSame('Belanja Transportasi', $row->account_name);

        $response = $this->withSession($this->sesi())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload([
                'id' => $row->id,
                'account_name' => 'Belanja Transportasi Lokal',
            ]));
        $response->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Belanja Transportasi Lokal', $this->definitions()->where('id', $row->id)->value('account_name'));
    }

    public function test_store_rejects_duplicate_and_invalid_group_key(): void
    {
        KertasKerjaAccountGroups::seedMissing();

        $response = $this->withSession($this->sesi())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload([
                'parent_code' => '5.1.02.01',
                'group_key' => 'konsumsi',
            ]));
        $response->assertOk()->assertJson(['ok' => false]);

        $response = $this->withSession($this->sesi())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload([
                'group_key' => 'Tidak Valid!',
            ]));
        $response->assertOk()->assertJson(['ok' => false]);
        $this->assertSame(9, $this->definitions()->count());
    }

    public function test_seed_does_not_overwrite_user_edits(): void
    {
        KertasKerjaAccountGroups::seedMissing();
        $this->definitions()->where('account_code', '5.1.02.01#konsumsi')
            ->update(['account_name' => 'Belanja Konsumsi Versi Sekolah']);

        KertasKerjaAccountGroups::seedMissing();

        $this->assertSame('Belanja Konsumsi Versi Sekolah', $this->definitions()
            ->where('account_code', '5.1.02.01#konsumsi')->value('account_name'));
        $this->assertSame(9, $this->definitions()->count());
    }

    public function test_destroy_and_reset_defaults(): void
    {
        KertasKerjaAccountGroups::seedMissing();
        $row = $this->definitions()->where('account_code', '5.1.02.02#sewa')->first();

        $this->withSession($this->sesi())
            ->post(route('spj.periodic-reports.kk-groups.destroy', ['id' => $row->id]))
            ->assertRedirect(route('spj.periodic-reports.kk-groups'));
        $this->assertSame(8, $this->definitions()->count());

        $this->withSession($this->sesi())
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload())
            ->assertRedirect(route('spj.periodic-reports.kk-groups'));
        $this->assertSame(9, $this->definitions()->count());

        $this->withSession($this->sesi())
            ->post(route('spj.periodic-reports.kk-groups.reset'))
            ->assertRedirect(route('spj.periodic-reports.kk-groups'));
        $this->assertSame(9, $this->definitions()->count());
        $this->assertTrue($this->definitions()->where('account_code', '5.1.02.02#sewa')->exists());
        $this->assertNull($this->definitions()->where('account_code', '5.1.02.02#transportasi')->first());
    }

    public function test_non_admin_cannot_mutate(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'OPERATOR', 'school_id' => $this->school->id]));

        $this->withSession($this->sesi())
            ->post(route('spj.periodic-reports.kk-groups.store'), $this->payload())
            ->assertForbidden();
        $this->withSession($this->sesi())
            ->post(route('spj.periodic-reports.kk-groups.reset'))
            ->assertForbidden();
        $this->assertSame(0, $this->definitions()->count());
    }
}
