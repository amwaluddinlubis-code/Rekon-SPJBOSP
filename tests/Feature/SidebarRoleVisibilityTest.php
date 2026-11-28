<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\User;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SidebarRoleVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private int $schoolId;

    protected function setUp(): void
    {
        parent::setUp();

        // Halaman contoh harus memuat sidebar aplikasi; sesudah
        // Asisten Operator dihapus tidak ada lagi halaman sidebar
        // di luar konteks sekolah aktif, jadi tes ini memakai
        // hub Laporan Periode dengan database file terisolasi
        // (pola KertasKerjaGroupPageTest).
        File::deleteDirectory(storage_path('framework/testing/sidebar-visibility'));
        config()->set('spj.databases_root', storage_path('framework/testing/sidebar-visibility/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10209999',
            'school_code' => 'SCH-SIDEBAR',
            'name' => 'SD Uji Sidebar',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);
        $this->schoolId = $school->id;

        $fund = FundSource::query()->create(['code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $year = FiscalYear::query()->create(['year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => $fund->id]);
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $year->id,
            'active_fund_source_id' => $fund->id,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('school');

        parent::tearDown();
    }

    public function test_viewer_sees_no_write_actions(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER, 'school_id' => $this->schoolId]));

        // Aserti berbasis URL karena kamus x-ui-language memuat label mentah di semua halaman.
        $response = $this->get('/laporan-periode')->assertOk();
        $response->assertSee('data-sinkron', false);
        $response->assertSee('pilih-sekolah', false);
        $response->assertDontSee('sinkronisasi/arkas', false);
        $response->assertDontSee('pengaturan/user', false);
        $response->assertDontSee('pengaturan/format-penomoran', false);
        $response->assertDontSee('pengaturan/impersonate', false);
    }

    public function test_operator_sees_sync_but_no_admin_menu(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR, 'school_id' => $this->schoolId]));

        $response = $this->get('/laporan-periode')->assertOk();
        $response->assertSee('sinkronisasi/arkas', false);
        $response->assertSee('pengaturan/format-penomoran', false);
        $response->assertSee('pilih-sekolah', false);
        $response->assertDontSee('pengaturan/user', false);
        $response->assertDontSee('pengaturan/impersonate', false);
        $response->assertDontSee('pengaturan/database-reset', false);
    }

    public function test_admin_sees_everything(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'school_id' => $this->schoolId]));

        $response = $this->get('/laporan-periode')->assertOk();
        $response->assertSee('sinkronisasi/arkas', false);
        $response->assertSee('pengaturan/user', false);
        $response->assertSee('pengaturan/format-penomoran', false);
        $response->assertSee('pilih-sekolah', false);
    }
}
