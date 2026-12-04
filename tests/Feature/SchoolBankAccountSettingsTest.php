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

/**
 * Nomor Rekening Sekolah: diisi dari panel Pengaturan Sekolah
 * (school_profiles.bank_account_number per tahun anggaran), lalu
 * tercetak pada baris No. Rekening blok DATA SEKOLAH Laporan BPK.
 */
class SchoolBankAccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(storage_path('framework/testing/bank-account'));
        config()->set('spj.databases_root', storage_path('framework/testing/bank-account/school-dbs'));
        DB::purge('school');

        $this->school = School::query()->create([
            'npsn' => '10208246',
            'school_code' => 'SCH-BANK',
            'name' => 'SD NEGERI 316 RANTO PANJANG',
            'address' => 'Jl. Lintas Ranto Baek',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($this->school);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP-REG', 'name' => 'BOS Reguler']);
        $this->year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        DB::connection('school')->table('school_profiles')->insert([
            'fiscal_year_id' => $this->year->id,
            'principal_name' => 'Ubaidah Nasution, S.Pd.',
            'principal_nip' => '197002012000032007',
            'treasurer_name' => 'Tarmini, S.Pd.',
            'treasurer_nip' => '198603312022212019',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->seedMirrorRow('SLD-B', ['ID_KAS_UMUM' => 'SLD-B', 'KATEGORI_BKU' => 'SALDO_AWAL', 'REK_BKU' => 'Saldo Awal Bank', 'TANGGAL_TRANSAKSI' => '2026-01-01', 'URAIAN' => 'Saldo Bank Des 2025', 'JUMLAH' => 1000000, 'ID_REF_SUMBER_DANA' => 1]);
        $this->seedMirrorRow('TRM-1', ['ID_KAS_UMUM' => 'TRM-1', 'KATEGORI_BKU' => 'PENERIMAAN', 'REK_BKU' => 'Terima Dana BOS', 'NO_BUKTI' => 'BBU01', 'TANGGAL_TRANSAKSI' => '2026-02-21', 'URAIAN' => 'Terima Dana BOSP', 'JUMLAH' => 58050000, 'ID_REF_SUMBER_DANA' => 1]);

        $this->withoutMiddleware();
        $this->withViewErrors([]);
        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $this->school->id]));
    }

    protected function tearDown(): void
    {
        DB::purge('school');
        parent::tearDown();
    }

    private function seedMirrorRow(string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        DB::connection('school')->table('arkas_mirror_kas_umum')->insert([
            'source_key' => $key,
            'payload' => $json,
            'source_hash' => hash('sha256', $json),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function sesi(): array
    {
        return [
            'active_school_id' => $this->school->id,
            'active_fiscal_year_id' => $this->year->id,
            'active_fund_source_id' => 1,
        ];
    }

    public function test_bank_account_number_saved_from_settings_and_printed_on_bpk(): void
    {
        // Panel Pengaturan Sekolah menampilkan isian Nomor Rekening.
        $this->withSession($this->sesi())
            ->get(route('schools.settings'))
            ->assertOk()
            ->assertSee('name="bank_account_number"', false)
            ->assertSee('Nomor Rekening Sekolah', false);

        // Sebelum diisi, cetak BPK memakai placeholder titik-titik resmi.
        $this->withSession($this->sesi())
            ->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1')
            ->assertOk()
            ->assertSee('……………………', false)
            ->assertDontSee('345.01.02.000027-4', false);

        // Simpan lewat jalur pengaturan yang sama dengan field profil lain.
        $this->withSession($this->sesi())
            ->put(route('schools.profile.update'), [
                'npsn' => $this->school->npsn,
                'school_code' => $this->school->school_code,
                'name' => $this->school->name,
                'address' => $this->school->address,
                'desa' => '',
                'district' => $this->school->district,
                'regency' => $this->school->regency,
                'province' => $this->school->province,
                'principal_name' => 'Ubaidah Nasution, S.Pd.',
                'principal_nip' => '197002012000032007',
                'treasurer_name' => 'Tarmini, S.Pd.',
                'treasurer_nip' => '198603312022212019',
                'bank_account_number' => '345.01.02.000027-4',
                'document_storage_path' => '/tmp',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $stored = DB::connection('school')->table('school_profiles')
            ->where('fiscal_year_id', $this->year->id)
            ->value('bank_account_number');
        $this->assertSame('345.01.02.000027-4', $stored);

        // Cetak BPK kini menampilkan nomor rekening pada baris No. Rekening.
        $this->withSession($this->sesi())
            ->get('/laporan-periode/triwulan/bpk_bos/cetak?periode_laporan=1')
            ->assertOk()
            ->assertSee('345.01.02.000027-4', false);
    }
}
