<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RpdDocument;
use App\Models\RpdRecipient;
use App\Models\School;
use App\Models\User;
use App\Services\RpdDisbursementService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class RpdDisbursementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Pola WebRouteSmokeTest/KertasKerjaGroupPageTest: request
        // HTTP mengaktifkan koneksi file sekolah lewat provisioning,
        // jadi fixture memakai database file terisolasi (bukan
        // :memory:) agar aktivasi di tengah test tidak berpindah
        // ke database sekolah lain.
        File::deleteDirectory(storage_path('framework/testing/rpd-disbursement'));
        config()->set('spj.databases_root', storage_path('framework/testing/rpd-disbursement/school-dbs'));
        DB::purge('school');

        $school = School::query()->create([
            'npsn' => '10208183',
            'school_code' => 'SCH-RPD-AJU',
            'name' => 'SD Negeri 318 Bangun Saroha',
            'address' => 'Bangun Saroha',
            'desa' => 'Bangun Saroha',
            'district' => 'Ranto Baek',
            'regency' => 'Mandailing Natal',
            'province' => 'Sumatera Utara',
        ]);
        app(SchoolDatabaseManager::class)->provision($school);

        $fund = FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP Reguler']);
        $year = FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        DB::connection('school')->table('school_profiles')->insert([
            'fiscal_year_id' => $year->id,
            'principal_name' => 'Wilda, S.Pd.',
            'principal_nip' => '198111072005022004',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'school_id' => $school->id]));
        $this->withoutMiddleware();
        session()->put([
            'active_school_id' => $school->id,
            'active_fiscal_year_id' => $year->id,
            'active_fund_source_id' => $fund->id,
        ]);

        $this->seedData();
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

    private function seedData(): void
    {
        $this->seedMirrorRow('arkas_mirror_anggaran', 'ANG-1', [
            'ID_ANGGARAN' => 'ANG-1', 'TAHUN_ANGGARAN' => 2026, 'ID_REF_SUMBER_DANA' => 1,
            'IS_AKTIF' => 1, 'IS_APPROVE' => 1,
            'LAST_UPDATE' => '2026-01-10 08:00:00', 'CREATE_DATE' => '2026-01-05 05:00:00',
        ]);
        // ATK: pecahan per bulan 500rb x3; BKU Februari 500rb.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-ATK', [
            'ID_RAPBS' => 'R-ATK', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Pengelolaan Kantor', 'KODE_REKENING' => '5.1.02.01.01.0024',
            'URAIAN' => 'Pembelian ATK Kantor', 'JUMLAH' => 1500000,
        ]);
        foreach ([81 => 500000, 82 => 500000, 83 => 500000] as $periodId => $amount) {
            $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-ATK-'.$periodId, [
                'ID_RAPBS_PERIODE' => 'PP-ATK-'.$periodId, 'ID_RAPBS' => 'R-ATK',
                'ID_PERIODE' => (string) $periodId, 'JUMLAH' => $amount,
            ]);
        }
        // Konsumsi: kode persis 0052, tanpa pecahan periode.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KONSUMSI', [
            'ID_RAPBS' => 'R-KONSUMSI', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.21.',
            'NAMA_KEGIATAN' => 'Rapat ARKAS', 'KODE_REKENING' => '5.1.02.01.01.0052',
            'URAIAN' => 'Belanja Makanan dan Minuman Rapat', 'JUMLAH' => 800000,
        ]);
        // Buku: belanja modal aset tetap lainnya -> KIB E.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-BUKU', [
            'ID_RAPBS' => 'R-BUKU', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '05.02.05.',
            'NAMA_KEGIATAN' => 'Pengadaan Buku', 'KODE_REKENING' => '5.2.05.01.01.0004',
            'URAIAN' => 'Pengadaan Buku Teks Utama', 'JUMLAH' => 2000000,
        ]);
        // Listrik: jasa kantor berkata kunci utilitas.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-LISTRIK', [
            'ID_RAPBS' => 'R-LISTRIK', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Pengelolaan Kantor', 'KODE_REKENING' => '5.1.02.02.01.0005',
            'URAIAN' => 'Pembayaran Token Listrik', 'JUMLAH' => 300000,
        ]);
        // Jasa operator: terealisasi penuh di BKU -> tidak tersedia.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-HABIS', [
            'ID_RAPBS' => 'R-HABIS', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Pengelolaan Kantor', 'KODE_REKENING' => '5.1.02.02.01.0001',
            'URAIAN' => 'Belanja Jasa Operator Komputer', 'JUMLAH' => 600000,
        ]);

        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-ATK-FEB', [
            'ID_KAS_UMUM' => 'K-ATK-FEB', 'KATEGORI_BKU' => 'BELANJA', 'ID_RAPBS' => 'R-ATK',
            'TANGGAL_TRANSAKSI' => '2026-02-10', 'JUMLAH' => 500000, 'URAIAN' => 'Beli ATK',
        ]);
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-HABIS-JAN', [
            'ID_KAS_UMUM' => 'K-HABIS-JAN', 'KATEGORI_BKU' => 'BELANJA', 'ID_RAPBS' => 'R-HABIS',
            'TANGGAL_TRANSAKSI' => '2026-01-15', 'JUMLAH' => 600000, 'URAIAN' => 'Bayar Operator',
        ]);
        // Penerimaan tidak boleh mengurangi sisa.
        $this->seedMirrorRow('arkas_mirror_kas_umum', 'K-TERIMA', [
            'ID_KAS_UMUM' => 'K-TERIMA', 'KATEGORI_BKU' => 'PENERIMAAN', 'ID_RAPBS' => 'R-BUKU',
            'TANGGAL_TRANSAKSI' => '2026-01-05', 'JUMLAH' => 999999, 'URAIAN' => 'Terima BOS',
        ]);
    }

    /** @return array<string,array<string,mixed>> */
    private function candidatesByRapbs(): array
    {
        $candidates = app(RpdDisbursementService::class)->candidates(1, 1, [1, 2, 3]);
        $byId = [];
        foreach ($candidates as $candidate) {
            $byId[$candidate['source_rapbs_id']] = $candidate;
        }

        return $byId;
    }

    private function createDocument(): RpdDocument
    {
        $response = $this->post('/laporan-periode/rpd-pencairan', [
            'quarter_label' => 'I ( SATU )',
            'start_month' => 1,
            'sign_place' => 'Bangun Saroha',
            'sign_date' => '2026-03-24',
        ]);
        $document = RpdDocument::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('spj.periodic-reports.rpd.show', $document->id));

        return $document;
    }

    public function test_candidates_compute_plan_realization_availability_and_categories(): void
    {
        $byId = $this->candidatesByRapbs();

        $this->assertSame(1500000.0, $byId['R-ATK']['plan']);
        $this->assertSame(500000.0, $byId['R-ATK']['realized']);
        $this->assertSame(1000000.0, $byId['R-ATK']['available']);
        $this->assertSame('persediaan', $byId['R-ATK']['category_key']);
        $this->assertSame('non_tunai', $byId['R-ATK']['payment_type']);

        $this->assertSame(800000.0, $byId['R-KONSUMSI']['available']);
        $this->assertSame('konsumsi', $byId['R-KONSUMSI']['category_key']);
        $this->assertSame('tunai', $byId['R-KONSUMSI']['payment_type']);

        $this->assertSame(2000000.0, $byId['R-BUKU']['available']);
        $this->assertSame('kib_e', $byId['R-BUKU']['category_key']);

        $this->assertSame('utilitas', $byId['R-LISTRIK']['category_key']);
        $this->assertSame(300000.0, $byId['R-LISTRIK']['available']);

        // Sudah terealisasi penuh di BKU: tetap tampil sebagai kandidat
        // tetapi sisa nol sehingga tidak dapat dipilih.
        $this->assertSame(0.0, $byId['R-HABIS']['available']);
    }

    public function test_create_document_snapshots_month_needs(): void
    {
        $document = $this->createDocument();

        // Bulan 1: pecahan Jan ATK 500rb + baris tanpa pecahan (tahunan
        // masuk bulan pertama) 800rb + 2jt + 300rb + 600rb.
        $this->assertSame(4200000.0, $document->need_month_1);
        $this->assertSame(500000.0, $document->need_month_2);
        $this->assertSame(500000.0, $document->need_month_3);
        $this->assertSame([1, 2, 3], $document->months());
    }

    public function test_add_items_with_custom_amount_and_rejections(): void
    {
        $document = $this->createDocument();

        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-ATK'],
            'jumlah' => ['R-ATK' => 750000],
        ])->assertSessionHas('sukses');

        $item = $document->items()->sole();
        $this->assertSame(750000.0, $item->requested_amount);
        $this->assertSame(1500000.0, $item->plan_amount);
        $this->assertSame(500000.0, $item->realized_amount);
        $this->assertSame('persediaan', $item->category_key);

        // Item habis tidak dapat ditambahkan.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-HABIS'],
            'jumlah' => ['R-HABIS' => 100000],
        ])->assertSessionHas('galat');
        $this->assertSame(1, $document->items()->count());

        // Jumlah melebihi sisa tersedia ditolak.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-KONSUMSI'],
            'jumlah' => ['R-KONSUMSI' => 900000],
        ])->assertSessionHas('galat');
        $this->assertSame(1, $document->items()->count());
    }

    public function test_claims_from_other_document_reduce_availability(): void
    {
        $first = $this->createDocument();
        $this->post('/laporan-periode/rpd-pencairan/'.$first->id.'/tambah-item', [
            'pilih' => ['R-ATK'],
            'jumlah' => ['R-ATK' => 750000],
        ]);

        $second = $this->createDocument();
        $candidates = app(RpdDisbursementService::class)->candidates(1, 1, [1, 2, 3], $second->id);
        $atk = collect($candidates)->firstWhere('source_rapbs_id', 'R-ATK');
        $this->assertSame(750000.0, $atk['claimed']);
        $this->assertSame(250000.0, $atk['available']);

        $this->post('/laporan-periode/rpd-pencairan/'.$second->id.'/tambah-item', [
            'pilih' => ['R-ATK'],
            'jumlah' => ['R-ATK' => 300000],
        ])->assertSessionHas('galat');

        $this->post('/laporan-periode/rpd-pencairan/'.$second->id.'/tambah-item', [
            'pilih' => ['R-ATK'],
            'jumlah' => ['R-ATK' => 250000],
        ])->assertSessionHas('sukses');
        $this->assertSame(1, $second->items()->count());
    }

    public function test_update_item_validates_amount_and_remembers_recipient(): void
    {
        $document = $this->createDocument();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-BUKU'],
            'jumlah' => ['R-BUKU' => 1500000],
        ]);
        $item = $document->items()->sole();

        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/item/'.$item->id, [
            'requested_amount' => 1800000,
            'category_key' => 'kib_e',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '900123456789',
            'recipient_account_name' => 'CV Sumber Ilmu',
        ])->assertSessionHas('sukses');

        $item->refresh();
        $this->assertSame(1800000.0, $item->requested_amount);
        $this->assertSame('900123456789', $item->recipient_account_number);
        $this->assertDatabaseHas('rpd_recipients', [
            'name' => 'CV Sumber Ilmu',
            'account_number' => '900123456789',
        ], 'school');
        $this->assertNotNull(RpdRecipient::query()->first());

        // Melebihi rencana - realisasi (2jt) ditolak.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/item/'.$item->id, [
            'requested_amount' => 2100000,
            'category_key' => 'kib_e',
            'payment_type' => 'non_tunai',
        ])->assertSessionHas('galat');
        $this->assertSame(1800000.0, $item->refresh()->requested_amount);
    }

    public function test_index_and_work_pages_render(): void
    {
        $this->get('/laporan-periode/rpd-pencairan')
            ->assertOk()
            ->assertSee('RPD Pengajuan Pencairan')
            ->assertSee('Buat Dokumen Baru');

        $document = $this->createDocument();
        $this->get('/laporan-periode/rpd-pencairan/'.$document->id)
            ->assertOk()
            ->assertSee('Pilih Item dari RPD Triwulan')
            ->assertSee('Pembelian ATK Kantor')
            ->assertSee('Habis / sudah terpakai');
    }

    public function test_print_renders_dinas_format_and_recap(): void
    {
        $document = $this->createDocument();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-ATK', 'R-KONSUMSI'],
            'jumlah' => ['R-ATK' => 1000000, 'R-KONSUMSI' => 800000],
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/cetak');
        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS', $html);
        $this->assertStringContainsString('TRIWULAN I ( SATU )', $html);
        $this->assertStringContainsString('SD Negeri 318 Bangun Saroha', $html);
        $this->assertStringContainsString('RKAS Bulan Januari 2026', $html);
        $this->assertStringContainsString('Pembelian ATK Kantor', $html);
        $this->assertStringContainsString('Belanja Makanan dan Minuman Rapat', $html);
        $this->assertStringContainsString('GRAND TOTAL', $html);
        $this->assertStringContainsString('1.800.000', $html);
        $this->assertStringContainsString('Wilda, S.Pd.', $html);
        $this->assertStringContainsString('NIP. 198111072005022004', $html);
    }

    public function test_excel_export_matches_dinas_layout_with_formulas_and_orange_inputs(): void
    {
        $document = $this->createDocument();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/tambah-item', [
            'pilih' => ['R-ATK', 'R-KONSUMSI'],
            'jumlah' => ['R-ATK' => 1000000, 'R-KONSUMSI' => 800000],
        ]);
        $item = $document->items()->where('source_rapbs_id', 'R-ATK')->sole();
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/item/'.$item->id, [
            'requested_amount' => 1000000,
            'category_key' => 'persediaan',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '111222333',
            'recipient_account_name' => 'UD Berkah ATK',
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/excel');
        $response->assertOk();
        $downloaded = $response->baseResponse->getFile();
        $this->assertNotNull($downloaded);
        $path = tempnam(sys_get_temp_dir(), 'rpd-test-').'.xlsx';
        copy($downloaded->getPathname(), $path);

        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('RPD');
        $this->assertNotNull($sheet);
        $this->assertSame('FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS', $sheet->getCell('A1')->getValue());
        $this->assertSame('TRIWULAN I ( SATU )', $sheet->getCell('A2')->getValue());
        $this->assertSame('SD Negeri 318 Bangun Saroha', $sheet->getCell('C5')->getValue());

        // Cari baris rincian ATK: kolom E/F oranye dan berisi penerima.
        $foundRow = null;
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell('D'.$row->getRowIndex())->getValue() === 'Pembelian ATK Kantor') {
                $foundRow = $row->getRowIndex();
                break;
            }
        }
        $this->assertNotNull($foundRow);
        $this->assertSame('111222333', (string) $sheet->getCell('E'.$foundRow)->getValue());
        $this->assertSame('UD Berkah ATK', $sheet->getCell('F'.$foundRow)->getValue());
        $this->assertSame('FFC000', $sheet->getStyle('E'.$foundRow)->getFill()->getStartColor()->getRGB());
        $this->assertSame(1000000.0, (float) $sheet->getCell('G'.$foundRow)->getValue());

        // Total kebutuhan adalah rumus SUM; grand total rumus penjumlahan
        // baris Tunai + Non Tunai.
        $this->assertSame('=SUM(G11:G13)', $sheet->getCell('G14')->getValue());
        $grandFormula = null;
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell('B'.$row->getRowIndex())->getValue() === 'GRAND TOTAL') {
                $grandFormula = (string) $sheet->getCell('G'.$row->getRowIndex())->getValue();
                break;
            }
        }
        $this->assertNotNull($grandFormula);
        $this->assertStringStartsWith('=G', $grandFormula);
        $this->assertStringContainsString('+G', $grandFormula);

        $book->disconnectWorksheets();
        @unlink($path);
    }

    public function test_document_outside_active_context_is_not_accessible(): void
    {
        $document = $this->createDocument();
        session()->put('active_fund_source_id', 999);

        $this->get('/laporan-periode/rpd-pencairan/'.$document->id)->assertNotFound();
    }
}
