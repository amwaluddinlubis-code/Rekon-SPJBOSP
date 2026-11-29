<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RpdDocument;
use App\Models\RpdItem;
use App\Models\RpdPlan;
use App\Models\School;
use App\Models\User;
use App\Services\RpdDisbursementService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Validasi item Rencana Belanja RPD Pengajuan terhadap revisi
 * ARKAS terakhir (permintaan Wilda 2026-11-29): item yang sudah
 * tersimpan dibandingkan dengan baris yang sama pada revisi
 * terakhir (LAST_UPDATE + is_delete = 0). Perbedaan hanya
 * peringatan visual — tidak memblokir simpan.
 */
class RpdPlanValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(storage_path('framework/testing/rpd-plan-validation'));
        config()->set('spj.databases_root', storage_path('framework/testing/rpd-plan-validation/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10260756',
            'school_code' => 'SCH-RPD-VALID',
            'name' => 'SMP Negeri 2 Ranto Baek',
            'address' => 'Ranto Baek',
            'desa' => 'Ranto Baek',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);

        $fund = FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]));
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $year->id,
            'active_fund_source_id' => $fund->id,
        ]);

        $this->seedOldRevision();
    }

    protected function tearDown(): void
    {
        DB::purge('school');

        parent::tearDown();
    }

    private function seedMirrorRow(string $table, string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        DB::connection('school')->table($table)->insert([
            'source_key' => $key,
            'payload' => $json,
            'source_hash' => hash('sha256', $json),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedItem(string $anggaranId, string $rapbsId, string $description, string $accountCode, float $volume, float $unitPrice): void
    {
        $amount = $volume * $unitPrice;
        $this->seedMirrorRow('arkas_mirror_rapbs', $rapbsId, [
            'ID_RAPBS' => $rapbsId, 'ID_ANGGARAN' => $anggaranId, 'KODE_KEGIATAN' => '06.05.08.',
            'NAMA_KEGIATAN' => 'Pembelian Bahan Habis Pakai', 'KODE_REKENING' => $accountCode,
            'URAIAN' => $description, 'JUMLAH' => $amount,
            'VOLUME' => $volume, 'SATUAN' => 'buah', 'HARGA_SATUAN' => $unitPrice,
        ]);
        // Periode 81 = Januari (bulan cakupan dokumen TW I).
        $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-'.$rapbsId, [
            'ID_RAPBS_PERIODE' => 'PP-'.$rapbsId, 'ID_RAPBS' => $rapbsId,
            'ID_PERIODE' => '81', 'JUMLAH' => $amount,
            'VOLUME' => $volume, 'SATUAN' => 'buah', 'HARGA_SATUAN' => $unitPrice,
        ]);
    }

    /** Revisi lama ANG-1: lima item olahraga. */
    private function seedOldRevision(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-1', [
            'ID_ANGGARAN' => 'ANG-1', 'TAHUN_ANGGARAN' => 2026, 'ID_REF_SUMBER_DANA' => 1,
            'IS_AKTIF' => 1, 'IS_APPROVE' => 1,
            'LAST_UPDATE' => '2026-01-10 08:00:00', 'CREATE_DATE' => '2026-01-05 05:00:00',
        ]);
        $this->seedItem('ANG-1', 'R-RAKET', 'Raket Badminton', '5.1.02.01.01.0005', 6, 175000);
        $this->seedItem('ANG-1', 'R-BOLA', 'Bola Voli', '5.1.02.01.01.0005', 10, 50000);
        $this->seedItem('ANG-1', 'R-NET', 'Net Voli', '5.1.02.01.01.0005', 2, 300000);
        $this->seedItem('ANG-1', 'R-SEPATU', 'Sepatu Olahraga', '5.1.02.01.01.0005', 5, 200000);
        $this->seedItem('ANG-1', 'R-PELUIT', 'Peluit', '5.1.02.01.01.0005', 4, 25000);
    }

    /**
     * Revisi baru ANG-2 (LAST_UPDATE terbaru, ID_RAPBS baru per
     * item — pola ARKAS): raket 6→4, bola harga naik, net ganti
     * kode rekening, sepatu hilang, peluit tetap.
     */
    private function seedNewRevision(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-2', [
            'ID_ANGGARAN' => 'ANG-2', 'TAHUN_ANGGARAN' => 2026, 'ID_REF_SUMBER_DANA' => 1,
            'IS_AKTIF' => 1, 'IS_APPROVE' => 0,
            'LAST_UPDATE' => '2026-11-21 09:00:00', 'CREATE_DATE' => '2026-11-20 09:00:00',
        ]);
        $this->seedItem('ANG-2', 'R-RAKET-2', 'Raket Badminton', '5.1.02.01.01.0005', 4, 175000);
        $this->seedItem('ANG-2', 'R-BOLA-2', 'Bola Voli', '5.1.02.01.01.0005', 10, 60000);
        $this->seedItem('ANG-2', 'R-NET-2', 'Net Voli', '5.1.02.01.01.0006', 2, 300000);
        $this->seedItem('ANG-2', 'R-PELUIT-2', 'Peluit', '5.1.02.01.01.0005', 4, 25000);
    }

    private function createDocument(): RpdDocument
    {
        $this->post('/laporan-periode/rpd-pencairan', [
            'quarter_label' => 'I ( SATU )',
            'start_month' => 1,
            'sign_place' => 'Ranto Baek',
            'sign_date' => '2026-03-24',
        ]);

        return RpdDocument::query()->latest('id')->firstOrFail();
    }

    /** Susun satu baris rencana berisi kelima item lewat alur pemilih. */
    private function storeFullPlan(RpdDocument $document): RpdPlan
    {
        $payload = [
            'pilih' => ['R-RAKET', 'R-BOLA', 'R-NET', 'R-SEPATU', 'R-PELUIT'],
            'volume' => ['R-RAKET' => 6, 'R-BOLA' => 10, 'R-NET' => 2, 'R-SEPATU' => 5, 'R-PELUIT' => 4],
            'jumlah' => [],
            'description' => 'Pembelian Peralatan Olahraga',
            'payment_type' => 'non_tunai',
        ];
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/form', $payload)->assertOk();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana', $payload)->assertSessionHas('sukses');

        return RpdPlan::query()->latest('id')->firstOrFail();
    }

    /** @return array<string,array{status:string,issues:list<array{type:string,message:string}>}> hasil validasi per uraian item */
    private function validationByDescription(RpdDocument $document): array
    {
        $validation = app(RpdDisbursementService::class)->validatePlanItems($document->fresh());
        $byDescription = [];
        foreach (RpdItem::query()->where('rpd_document_id', $document->id)->get() as $item) {
            $byDescription[$item->description] = $validation['items'][(int) $item->id];
        }

        return $byDescription;
    }

    /** @param list<array{type:string,message:string}> $issues */
    private function issueTypes(array $issues): array
    {
        return array_map(fn (array $issue): string => $issue['type'], $issues);
    }

    public function test_validation_clean_when_arkas_unchanged(): void
    {
        $document = $this->createDocument();
        $this->storeFullPlan($document);

        $validation = app(RpdDisbursementService::class)->validatePlanItems($document->fresh());
        $this->assertSame(5, $validation['total_items']);
        $this->assertSame(0, $validation['different_count']);
        $this->assertSame(0, $validation['missing_count']);
        foreach ($validation['items'] as $item) {
            $this->assertSame('ok', $item['status']);
            $this->assertSame([], $item['issues']);
        }

        // Keadaan bersih: tanpa badge, icon button, maupun modal validasi.
        $html = (string) $this->get('/laporan-periode/rpd-pencairan/'.$document->id)->getContent();
        $this->assertStringNotContainsString('tombol-validasi', $html);
        $this->assertStringNotContainsString('modal-validasi', $html);
        $this->assertStringNotContainsString('item berbeda dari ARKAS', $html);
    }

    public function test_validation_detects_qty_price_account_and_missing_after_revision(): void
    {
        $document = $this->createDocument();
        $this->storeFullPlan($document);
        $this->seedNewRevision();

        $validation = app(RpdDisbursementService::class)->validatePlanItems($document->fresh());
        $this->assertSame(5, $validation['total_items']);
        $this->assertSame(4, $validation['different_count']);
        $this->assertSame(1, $validation['missing_count']);

        $byDescription = $this->validationByDescription($document);

        // Raket: ID_RAPBS baru pada revisi — tetap cocok lewat
        // identitas kode+uraian; volume 6→4 dan rencana kini
        // melebihi rencana ARKAS terbaru.
        $this->assertSame('different', $byDescription['Raket Badminton']['status']);
        $this->assertContains('plan', $this->issueTypes($byDescription['Raket Badminton']['issues']));
        $this->assertContains('exceeds', $this->issueTypes($byDescription['Raket Badminton']['issues']));

        // Bola: harga satuan 50.000 → 60.000.
        $this->assertSame('different', $byDescription['Bola Voli']['status']);
        $this->assertContains('unit_price', $this->issueTypes($byDescription['Bola Voli']['issues']));

        // Net: kode rekening berubah, tertangkap lewat uraian.
        $this->assertSame('different', $byDescription['Net Voli']['status']);
        $this->assertContains('account_code', $this->issueTypes($byDescription['Net Voli']['issues']));

        // Sepatu: tidak ada lagi pada revisi terakhir.
        $this->assertSame('missing', $byDescription['Sepatu Olahraga']['status']);
        $this->assertContains('missing', $this->issueTypes($byDescription['Sepatu Olahraga']['issues']));

        // Peluit: tidak berubah.
        $this->assertSame('ok', $byDescription['Peluit']['status']);
        $this->assertSame([], $byDescription['Peluit']['issues']);
    }

    public function test_validation_page_shows_compact_markers_and_modal(): void
    {
        $document = $this->createDocument();
        $this->storeFullPlan($document);
        $this->seedNewRevision();

        $html = (string) $this->get('/laporan-periode/rpd-pencairan/'.$document->id)->getContent();
        // Desain compact (keputusan Wilda 2026-11-29): badge kecil
        // pada judul tabel + icon button per baris/item yang
        // membuka modal; tanpa banner dan tanpa baris tambahan.
        $this->assertStringContainsString('4 item berbeda dari ARKAS', $html);
        $this->assertStringContainsString('tombol-validasi', $html);
        $this->assertStringContainsString('modal-validasi', $html);
        $this->assertStringContainsString('baris-rencana py-1', $html);
        $this->assertStringNotContainsString('Ada item rencana yang berbeda dari ARKAS terbaru', $html);
        // Rincian perbedaan tersedia untuk modal (data JSON).
        $this->assertStringContainsString('Rencana ARKAS berubah: kini 4 buah (Rp 700.000), saat rencana dibuat 6 buah (Rp 1.050.000).', $html);
        $this->assertStringContainsString('melebihi rencana ARKAS terbaru (Rp 700.000)', $html);
        $this->assertStringContainsString('Harga satuan berubah: Rp 50.000', $html);
        $this->assertStringContainsString('Kode rekening berubah: 5.1.02.01.01.0005', $html);
        $this->assertStringContainsString('Item ini tidak lagi ditemukan pada revisi ARKAS terakhir.', $html);
    }

    public function test_validation_does_not_block_saving(): void
    {
        $document = $this->createDocument();
        $this->storeFullPlan($document);
        $this->seedNewRevision();

        // Sesudah revisi, pemilih membaca ANG-2; peluit masih
        // tersedia sebagian (rencana lama mengklaim 4 dari 4 —
        // pakai bola yang rencananya naik harga tetapi volume
        // sama; klaim lama 500.000 dari rencana baru 600.000).
        $payload = [
            'pilih' => ['R-BOLA-2'],
            'volume' => ['R-BOLA-2' => 1],
            'jumlah' => [],
            'description' => 'Tambahan Bola Voli',
            'payment_type' => 'non_tunai',
        ];
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/form', $payload)->assertOk();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana', $payload)->assertSessionHas('sukses');
        $this->assertSame(2, RpdPlan::query()->where('rpd_document_id', $document->id)->count());
    }
}
