<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\RpdDocument;
use App\Models\RpdPlan;
use App\Models\RpdRecipient;
use App\Models\School;
use App\Models\User;
use App\Services\RpdDisbursementService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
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
        // ATK: pecahan per bulan 50 paket x 10rb = 500rb; BKU Februari 500rb.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-ATK', [
            'ID_RAPBS' => 'R-ATK', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.14.',
            'NAMA_KEGIATAN' => 'Pengelolaan Kantor', 'KODE_REKENING' => '5.1.02.01.01.0024',
            'URAIAN' => 'Pembelian ATK Kantor', 'JUMLAH' => 1500000,
            'VOLUME' => 150, 'SATUAN' => 'paket', 'HARGA_SATUAN' => 10000,
        ]);
        foreach ([81, 82, 83] as $periodId) {
            $this->seedMirrorRow('arkas_mirror_rapbs_periode', 'PP-ATK-'.$periodId, [
                'ID_RAPBS_PERIODE' => 'PP-ATK-'.$periodId, 'ID_RAPBS' => 'R-ATK',
                'ID_PERIODE' => (string) $periodId, 'JUMLAH' => 500000,
                'VOLUME' => 50, 'SATUAN' => 'paket', 'HARGA_SATUAN' => 10000,
            ]);
        }
        // Konsumsi: kode persis 0052, tanpa pecahan periode.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-KONSUMSI', [
            'ID_RAPBS' => 'R-KONSUMSI', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '03.03.21.',
            'NAMA_KEGIATAN' => 'Rapat ARKAS', 'KODE_REKENING' => '5.1.02.01.01.0052',
            'URAIAN' => 'Belanja Makanan dan Minuman Rapat', 'JUMLAH' => 800000,
            'VOLUME' => 80, 'SATUAN' => 'paket', 'HARGA_SATUAN' => 10000,
        ]);
        // Buku: belanja modal aset tetap lainnya -> KIB E.
        $this->seedMirrorRow('arkas_mirror_rapbs', 'R-BUKU', [
            'ID_RAPBS' => 'R-BUKU', 'ID_ANGGARAN' => 'ANG-1', 'KODE_KEGIATAN' => '05.02.05.',
            'NAMA_KEGIATAN' => 'Pengadaan Buku', 'KODE_REKENING' => '5.2.05.01.01.0004',
            'URAIAN' => 'Pengadaan Buku Teks Utama', 'JUMLAH' => 2000000,
            'VOLUME' => 40, 'SATUAN' => 'eksemplar', 'HARGA_SATUAN' => 50000,
        ]);
        // Listrik: jasa kantor berkata kunci utilitas, TANPA harga satuan
        // (baris jumlah langsung pada pemilih).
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
    private function candidatesByRapbs(?int $excludePlanId = null): array
    {
        $candidates = app(RpdDisbursementService::class)->candidates(1, 1, [1, 2, 3], $excludePlanId);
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

    /**
     * Jalankan alur penuh: pemilih -> form item terpilih -> simpan.
     *
     * @param  array<string,float>  $volumes  rapbs => volume rencana
     * @param  array<string,mixed>  $fields
     */
    private function storePlanViaFlow(RpdDocument $document, array $volumes, array $fields, array $amounts = []): RpdPlan
    {
        $pilih = array_keys($volumes);
        $payload = ['pilih' => $pilih, 'volume' => $volumes, 'jumlah' => $amounts];

        $form = $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/form', $payload);
        $form->assertOk()->assertSee('Susun Rencana Belanja');

        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana', array_merge($payload, $fields))
            ->assertSessionHas('sukses');

        return RpdPlan::query()->latest('id')->firstOrFail();
    }

    public function test_candidates_compute_plan_realization_availability_and_categories(): void
    {
        $byId = $this->candidatesByRapbs();

        $this->assertSame(1500000.0, $byId['R-ATK']['plan']);
        $this->assertSame(500000.0, $byId['R-ATK']['realized']);
        $this->assertSame(1000000.0, $byId['R-ATK']['available']);
        $this->assertSame('persediaan', $byId['R-ATK']['category_key']);
        // Volume/harga mengikuti pecahan periode: 3 x 50 paket @10rb.
        $this->assertSame(150.0, $byId['R-ATK']['volume']);
        $this->assertSame('paket', $byId['R-ATK']['unit']);
        $this->assertSame(10000.0, $byId['R-ATK']['unit_price']);

        $this->assertSame(800000.0, $byId['R-KONSUMSI']['available']);
        $this->assertSame('konsumsi', $byId['R-KONSUMSI']['category_key']);
        $this->assertSame(80.0, $byId['R-KONSUMSI']['volume']);
        $this->assertSame(10000.0, $byId['R-KONSUMSI']['unit_price']);

        $this->assertSame(2000000.0, $byId['R-BUKU']['available']);
        $this->assertSame('kib_e', $byId['R-BUKU']['category_key']);
        $this->assertSame(50000.0, $byId['R-BUKU']['unit_price']);

        $this->assertSame('utilitas', $byId['R-LISTRIK']['category_key']);
        $this->assertSame(300000.0, $byId['R-LISTRIK']['available']);
        $this->assertSame(0.0, $byId['R-LISTRIK']['unit_price']);

        $this->assertSame(0.0, $byId['R-HABIS']['available']);

        // Sisa JUMLAH item (bukan rupiah): sisa rupiah / harga satuan.
        $this->assertSame(100.0, $byId['R-ATK']['available_qty']);
        $this->assertSame(80.0, $byId['R-KONSUMSI']['available_qty']);
        $this->assertSame(40.0, $byId['R-BUKU']['available_qty']);
        $this->assertNull($byId['R-LISTRIK']['available_qty']);
        // R-HABIS juga tanpa harga satuan di RKAS -> sisa jumlah null.
        $this->assertNull($byId['R-HABIS']['available_qty']);

        // Urutan pemilih: yang masih bersisa dulu (urut kode),
        // yang sisanya sudah 0 paling belakang.
        $ordered = app(RpdDisbursementService::class)->candidates(1, 1, [1, 2, 3]);
        $this->assertSame(
            ['R-ATK', 'R-KONSUMSI', 'R-LISTRIK', 'R-BUKU', 'R-HABIS'],
            array_column($ordered, 'source_rapbs_id'),
        );
    }

    public function test_create_document_snapshots_month_needs(): void
    {
        $document = $this->createDocument();

        $this->assertSame(4200000.0, $document->need_month_1);
        $this->assertSame(500000.0, $document->need_month_2);
        $this->assertSame(500000.0, $document->need_month_3);
        $this->assertSame([1, 2, 3], $document->months());
    }

    public function test_plan_flow_combines_items_into_one_manual_line(): void
    {
        $document = $this->createDocument();

        $plan = $this->storePlanViaFlow($document, ['R-ATK' => 100, 'R-KONSUMSI' => 80], [
            'description' => 'Pembelian ATK dan Konsumsi Rapat',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '900123456789',
            'recipient_account_name' => 'CV Sumber Ilmu',
        ]);

        // Jumlah = kalkulasi item terpilih: 100x10rb + 80x10rb.
        $this->assertSame(1800000.0, $plan->amount);
        // Kategori campuran mengikuti alokasi terbesar (ATK 1jt > Konsumsi 800rb).
        $this->assertSame('persediaan', $plan->category_key);
        $this->assertSame('Pembelian ATK dan Konsumsi Rapat', $plan->description);
        $this->assertCount(2, $plan->items);
        $atk = $plan->items->firstWhere('source_rapbs_id', 'R-ATK');
        $this->assertSame(100.0, $atk->volume);
        $this->assertSame(10000.0, $atk->unit_price);
        $this->assertSame(1000000.0, $atk->requested_amount);
        $this->assertSame(1500000.0, $atk->plan_amount);
        $this->assertSame(500000.0, $atk->realized_amount);

        $this->assertDatabaseHas('rpd_recipients', [
            'name' => 'CV Sumber Ilmu',
            'account_number' => '900123456789',
        ], 'school');
        $this->assertNotNull(RpdRecipient::query()->first());
    }

    public function test_plan_total_above_available_is_rejected(): void
    {
        $document = $this->createDocument();

        // ATK tersedia 1.000.000; 101 paket x 10rb = 1.010.000 -> ditolak
        // sudah pada tahap form maupun simpan langsung.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/form', [
            'pilih' => ['R-ATK'], 'volume' => ['R-ATK' => 101],
        ])->assertSessionHas('galat');

        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana', [
            'pilih' => ['R-ATK'], 'volume' => ['R-ATK' => 101],
            'description' => 'Paksa', 'payment_type' => 'non_tunai',
        ])->assertSessionHas('galat');

        // Penolakan 101 paket menyebut batas SISA ITEM (tersisa 100),
        // bukan hanya sisa rupiah.
        $this->assertStringContainsString('sisa item', (string) session('galat'));

        // Item habis tidak dapat direncanakan.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana', [
            'pilih' => ['R-HABIS'], 'jumlah' => ['R-HABIS' => 100000],
            'description' => 'Paksa', 'payment_type' => 'non_tunai',
        ])->assertSessionHas('galat');

        $this->assertSame(0, RpdPlan::query()->count());
    }

    public function test_claims_across_plans_and_documents_block_double_use(): void
    {
        $first = $this->createDocument();
        $plan = $this->storePlanViaFlow($first, ['R-ATK' => 100], [
            'description' => 'ATK Habis Terencana', 'payment_type' => 'non_tunai',
        ]);

        // Dokumen yang sama maupun dokumen lain: ATK sudah habis teralokasi.
        $this->assertSame(0.0, $this->candidatesByRapbs()['R-ATK']['available']);
        $second = $this->createDocument();
        $this->post('/laporan-periode/rpd-pencairan/'.$second->id.'/rencana', [
            'pilih' => ['R-ATK'], 'volume' => ['R-ATK' => 1],
            'description' => 'Rebutan', 'payment_type' => 'non_tunai',
        ])->assertSessionHas('galat');

        // Menghapus rencana membebaskan alokasinya.
        $this->post('/laporan-periode/rpd-pencairan/'.$first->id.'/rencana/'.$plan->id.'/hapus')
            ->assertSessionHas('sukses');
        $this->assertSame(1000000.0, $this->candidatesByRapbs()['R-ATK']['available']);
    }

    public function test_update_plan_replaces_allocations_excluding_itself(): void
    {
        $document = $this->createDocument();
        $plan = $this->storePlanViaFlow($document, ['R-ATK' => 50], [
            'description' => 'ATK Sebagian', 'payment_type' => 'non_tunai',
        ]);
        $this->assertSame(500000.0, $plan->amount);

        // Halaman ubah menstage ulang alokasi miliknya sendiri tanpa
        // terhalang klaimnya sendiri. Jumlah item dapat diubah dan
        // ada tombol + Tambah Item di atas tabel beserta modal
        // pemilihnya berisi item di luar rencana.
        $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/'.$plan->id.'/ubah')
            ->assertOk()
            ->assertSee('Ubah Rencana Belanja')
            ->assertSee('ATK Sebagian')
            ->assertSee('500.000')
            ->assertSee('id="tombol-tambah-item"', false)
            ->assertSee('id="modal-tambah-item"', false)
            ->assertSee('name="volume[R-ATK]"', false)
            ->assertSee('Pengadaan Buku Teks Utama')
            ->assertSee('id="cari-item-tambah"', false);

        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/'.$plan->id, [
            'pilih' => ['R-ATK', 'R-BUKU'],
            'volume' => ['R-ATK' => 100, 'R-BUKU' => 40],
            'description' => 'ATK Penuh dan Buku',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '555',
            'recipient_account_name' => 'Toko Buku',
        ])->assertSessionHas('sukses');

        $plan->refresh();
        $this->assertSame(3000000.0, $plan->amount);
        $this->assertSame('ATK Penuh dan Buku', $plan->description);
        $this->assertCount(2, $plan->items);
    }

    public function test_edit_page_changes_quantities_adds_and_removes_items(): void
    {
        $document = $this->createDocument();
        $plan = $this->storePlanViaFlow($document, ['R-ATK' => 50, 'R-KONSUMSI' => 80], [
            'description' => 'ATK dan Konsumsi', 'payment_type' => 'tunai',
        ]);
        $this->assertSame(1300000.0, $plan->amount);

        // Ubah jumlah ATK 50 -> 25 dan tambahkan Listrik (mode jumlah)
        // lewat halaman ubah yang sama.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/'.$plan->id, [
            'pilih' => ['R-ATK', 'R-KONSUMSI', 'R-LISTRIK'],
            'volume' => ['R-ATK' => 25, 'R-KONSUMSI' => 80],
            'jumlah' => ['R-LISTRIK' => 100000],
            'description' => 'ATK dan Konsumsi',
            'payment_type' => 'tunai',
        ])->assertSessionHas('sukses');

        $plan->refresh();
        $this->assertSame(1150000.0, $plan->amount);
        $this->assertCount(3, $plan->items);
        $atk = $plan->items->firstWhere('source_rapbs_id', 'R-ATK');
        $this->assertSame(25.0, (float) $atk->volume);
        $this->assertSame(250000.0, (float) $atk->requested_amount);

        // Keluarkan Konsumsi dari rencana (tidak ikut pilih) ->
        // alokasinya terlepas dan itemnya hilang dari rencana.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/'.$plan->id, [
            'pilih' => ['R-ATK', 'R-LISTRIK'],
            'volume' => ['R-ATK' => 25],
            'jumlah' => ['R-LISTRIK' => 100000],
            'description' => 'ATK dan Konsumsi',
            'payment_type' => 'tunai',
        ])->assertSessionHas('sukses');

        $plan->refresh();
        $this->assertSame(350000.0, $plan->amount);
        $this->assertCount(2, $plan->items);
    }

    public function test_reorder_plans_within_category_persists_and_flows_to_outputs(): void
    {
        $document = $this->createDocument();
        $planA = $this->storePlanViaFlow($document, ['R-ATK' => 10], [
            'description' => 'Rencana A ATK',
            'payment_type' => 'non_tunai',
        ]);
        $planB = $this->storePlanViaFlow($document, ['R-ATK' => 20], [
            'description' => 'Rencana B ATK',
            'payment_type' => 'non_tunai',
        ]);
        $this->assertLessThan($planB->sort_order, $planA->sort_order);

        // Daftar urutan yang tidak lengkap ditolak.
        $this->postJson('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/urutan', [
            'kategori' => 'persediaan',
            'urutan' => [$planB->id],
        ])->assertStatus(422);

        // Tukar urutan: B sebelum A.
        $this->postJson('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/urutan', [
            'kategori' => 'persediaan',
            'urutan' => [$planB->id, $planA->id],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertGreaterThan($planB->fresh()->sort_order, $planA->fresh()->sort_order);

        // Urutan baru terbaca di halaman dokumen, cetak, dan Excel.
        $this->get('/laporan-periode/rpd-pencairan/'.$document->id)
            ->assertOk()
            ->assertSeeInOrder(['Rencana B ATK', 'Rencana A ATK'])
            ->assertSee('pegangan-seret', false)
            ->assertSee('grup-rencana', false)
            ->assertSee('tombol-rincian', false)
            ->assertSee('panel-rincian', false);
        $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/cetak')
            ->assertOk()
            ->assertSeeInOrder(['Rencana B ATK', 'Rencana A ATK']);

        $excel = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/excel');
        $excel->assertOk();
        $downloaded = $excel->baseResponse->getFile();
        $this->assertNotNull($downloaded);
        $path = tempnam(sys_get_temp_dir(), 'rpd-urutan-').'.xlsx';
        copy($downloaded->getPathname(), $path);
        $sheet = IOFactory::load($path)->getActiveSheet();
        $descriptions = [];
        $codeTypes = [];
        foreach ($sheet->getRowIterator() as $row) {
            $cellA = $sheet->getCell('A'.$row->getRowIndex());
            if (in_array((string) $cellA->getValue(), ['1.1', '1.17', '1.18'], true)) {
                $codeTypes[(string) $cellA->getValue()] = $cellA->getDataType();
            }
            $desc = (string) $sheet->getCell('D'.$row->getRowIndex())->getValue();
            if (str_starts_with($desc, 'Rencana ')) {
                $descriptions[] = $desc;
            }
        }
        unlink($path);
        $this->assertSame(['Rencana B ATK', 'Rencana A ATK'], $descriptions);
        // Nomor berkode titik (1.1 dst) wajib tersimpan sebagai TEKS
        // agar Excel tidak menampilkannya sebagai angka koma.
        $this->assertSame('s', $codeTypes['1.1'] ?? null);
        $this->assertSame('s', $codeTypes['1.17'] ?? null);
    }

    public function test_amount_mode_item_without_unit_price(): void
    {
        $document = $this->createDocument();

        $plan = $this->storePlanViaFlow($document, ['R-LISTRIK' => 0], [
            'description' => 'Token Listrik Triwulan I',
            'payment_type' => 'non_tunai',
        ], ['R-LISTRIK' => 250000]);

        $this->assertSame(250000.0, $plan->amount);
        $this->assertSame('utilitas', $plan->category_key);
        $this->assertSame(250000.0, $plan->items->sole()->requested_amount);
    }

    public function test_index_and_work_pages_render_with_rkas_minus_plan_info(): void
    {
        $this->get('/laporan-periode/rpd-pencairan')
            ->assertOk()
            ->assertSee('RPD Pengajuan Pencairan')
            ->assertSee('Buat Dokumen Baru');

        $document = $this->createDocument();

        // Pemilih menampilkan Sisa sebagai sisa JUMLAH item:
        // ATK tersisa 100 paket (150 rencana - 50 terealisasi).
        $pickerHtml = (string) $this->get('/laporan-periode/rpd-pencairan/'.$document->id)->getContent();
        $this->assertStringContainsString('sisa JUMLAH item', $pickerHtml);
        $this->assertStringContainsString('>100<span', $pickerHtml);
        // Modal pemilih punya pencarian item dan dikecualikan dari
        // paginasi tabel global agar pencarian menyaring semua baris.
        $this->assertStringContainsString('id="cari-item-pemilih"', $pickerHtml);
        $this->assertStringContainsString('data-pagination="none"', $pickerHtml);
        // Centang pemilih mengisi Jlh Rencana otomatis sebesar sisa item;
        // skrip perilaku itu wajib ikut ter-render di halaman dokumen.
        $this->assertStringContainsString('Jlh Rencana terisi otomatis seluruh sisa item', $pickerHtml);
        // Kepala Dokumen adalah panel lipat x-ui.form-section dengan
        // id panel tetap agar bisa dibuka/dilipat dari tombolnya.
        $this->assertStringContainsString('id="kepala-dokumen-rpd"', $pickerHtml);
        $this->assertStringContainsString('aria-controls="kepala-dokumen-rpd"', $pickerHtml);

        $this->storePlanViaFlow($document, ['R-ATK' => 100, 'R-KONSUMSI' => 80], [
            'description' => 'Pembelian ATK dan Konsumsi Rapat',
            'payment_type' => 'tunai',
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id);
        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('Tabel Rencana Belanja', $html);
        $this->assertStringContainsString('Pembelian ATK dan Konsumsi Rapat', $html);
        $this->assertStringContainsString('Pilih Item Belanja', $html);
        $this->assertStringContainsString('Jlh Rencana', $html);
        // RKAS 5.200.000 - Rencana 1.800.000 = Sisa 3.400.000.
        $this->assertStringContainsString('Sisa Belum Direncanakan', $html);
        $this->assertStringContainsString('5.200.000', $html);
        $this->assertStringContainsString('1.800.000', $html);
        $this->assertStringContainsString('3.400.000', $html);
        $this->assertStringContainsString('Habis / sudah terpakai', $html);
    }

    public function test_print_renders_plan_lines_and_recap(): void
    {
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100, 'R-KONSUMSI' => 80], [
            'description' => 'Pembelian ATK dan Konsumsi Rapat',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '900123456789',
            'recipient_account_name' => 'CV Sumber Ilmu',
        ]);
        $this->storePlanViaFlow($document, ['R-BUKU' => 40], [
            'description' => 'Pengadaan Buku Perpustakaan',
            'payment_type' => 'non_tunai',
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/cetak');
        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS', $html);
        $this->assertStringContainsString('TRIWULAN I ( SATU )', $html);
        $this->assertStringContainsString('SD Negeri 318 Bangun Saroha', $html);
        $this->assertStringContainsString('RKAS Bulan Januari 2026', $html);
        // Baris yang tercetak adalah rincian manual rencana, bukan uraian RKAS.
        $this->assertStringContainsString('Pembelian ATK dan Konsumsi Rapat', $html);
        $this->assertStringContainsString('Pengadaan Buku Perpustakaan', $html);
        $this->assertStringContainsString('CV Sumber Ilmu', $html);
        $this->assertStringContainsString('GRAND TOTAL', $html);
        $this->assertStringContainsString('3.800.000', $html);
        $this->assertStringContainsString('Wilda, S.Pd.', $html);
        $this->assertStringContainsString('NIP. 198111072005022004', $html);
    }

    public function test_excel_export_matches_dinas_layout_with_formulas_and_orange_inputs(): void
    {
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100], [
            'description' => 'Pembelian ATK Kantor Gabungan',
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

        $foundRow = null;
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell('D'.$row->getRowIndex())->getValue() === 'Pembelian ATK Kantor Gabungan') {
                $foundRow = $row->getRowIndex();
                break;
            }
        }
        $this->assertNotNull($foundRow);
        $this->assertSame('111222333', (string) $sheet->getCell('E'.$foundRow)->getValue());
        $this->assertSame('UD Berkah ATK', $sheet->getCell('F'.$foundRow)->getValue());
        $this->assertSame('FFC000', $sheet->getStyle('E'.$foundRow)->getFill()->getStartColor()->getRGB());
        $this->assertSame(1000000.0, (float) $sheet->getCell('G'.$foundRow)->getValue());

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

    /** Pasang gambar kop surat 1x1 pada sekolah aktif (disk lokal dipalsukan). */
    private function attachLetterhead(): void
    {
        Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('kop-surat/test.png', $png);
        School::query()->firstOrFail()->update(['letterhead_path' => 'kop-surat/test.png']);
    }

    public function test_print_shows_letterhead_when_uploaded(): void
    {
        $this->attachLetterhead();
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100], [
            'description' => 'Pembelian ATK Kantor Gabungan',
            'payment_type' => 'non_tunai',
        ]);

        $html = (string) $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/cetak')->getContent();
        $this->assertStringContainsString('class="kop"', $html);
        $this->assertStringContainsString('data:image/png;base64', $html);
        // Isi cetakan tidak berubah oleh kop.
        $this->assertStringContainsString('FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS', $html);
        $this->assertStringContainsString('Pembelian ATK Kantor Gabungan', $html);
        $this->assertStringContainsString('GRAND TOTAL', $html);
    }

    public function test_excel_includes_letterhead_and_shifts_rows(): void
    {
        $this->attachLetterhead();
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100], [
            'description' => 'Pembelian ATK Kantor Gabungan',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '111222333',
            'recipient_account_name' => 'UD Berkah ATK',
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/excel');
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'rpd-kop-').'.xlsx';
        copy($response->baseResponse->getFile()->getPathname(), $path);

        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('RPD');
        $this->assertNotNull($sheet);
        // Gambar kop tertanam dan seluruh isi bergeser satu baris.
        $this->assertSame(1, $sheet->getDrawingCollection()->count());
        $this->assertSame('FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS', $sheet->getCell('A2')->getValue());
        $this->assertSame('TRIWULAN I ( SATU )', $sheet->getCell('A3')->getValue());
        $this->assertSame('SD Negeri 318 Bangun Saroha', $sheet->getCell('C6')->getValue());
        $this->assertSame('NO', $sheet->getCell('A11')->getValue());
        $this->assertSame('=SUM(G12:G14)', $sheet->getCell('G15')->getValue());

        $foundRow = null;
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell('D'.$row->getRowIndex())->getValue() === 'Pembelian ATK Kantor Gabungan') {
                $foundRow = $row->getRowIndex();
                break;
            }
        }
        $this->assertNotNull($foundRow);
        $this->assertSame('FFC000', $sheet->getStyle('E'.$foundRow)->getFill()->getStartColor()->getRGB());
        $this->assertSame(1000000.0, (float) $sheet->getCell('G'.$foundRow)->getValue());

        $book->disconnectWorksheets();
        @unlink($path);
    }

    public function test_header_update_accepts_thousand_separated_values_and_stores_pure_numbers(): void
    {
        $document = $this->createDocument();

        // Halaman kerja menampilkan kebutuhan berpola ribuan.
        $show = $this->get('/laporan-periode/rpd-pencairan/'.$document->id);
        $show->assertOk();
        $html = (string) $show->getContent();
        $this->assertStringContainsString('data-uang-ribuan', $html);
        $this->assertStringContainsString('value="4.200.000"', $html);
        $this->assertStringContainsString('value="500.000"', $html);

        // Nilai berpola ribuan tersimpan sebagai angka murni.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/kepala', [
            'quarter_label' => 'I ( SATU )',
            'need_month_1' => '1.234.567',
            'need_month_2' => '0',
            'need_month_3' => '25.000.000',
            'sign_place' => null,
            'sign_date' => null,
        ])->assertRedirect();
        $document->refresh();
        $this->assertSame(1234567.0, $document->need_month_1);
        $this->assertSame(0.0, $document->need_month_2);
        $this->assertSame(25000000.0, $document->need_month_3);

        // Angka murni (tanpa pemisah) tetap diterima seperti sebelumnya.
        $this->post('/laporan-periode/rpd-pencairan/'.$document->id.'/kepala', [
            'quarter_label' => 'I ( SATU )',
            'need_month_1' => '7654321',
            'need_month_2' => '1000',
            'need_month_3' => '2000',
            'sign_place' => null,
            'sign_date' => null,
        ])->assertRedirect();
        $document->refresh();
        $this->assertSame(7654321.0, $document->need_month_1);
        $this->assertSame(1000.0, $document->need_month_2);
        $this->assertSame(2000.0, $document->need_month_3);
    }

    public function test_plans_print_renders_grouped_table_like_the_page(): void
    {
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100, 'R-KONSUMSI' => 80], [
            'description' => 'Pembelian ATK dan Konsumsi Rapat',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '900123456789',
            'recipient_account_name' => 'CV Sumber Ilmu',
        ]);
        $this->storePlanViaFlow($document, ['R-BUKU' => 40], [
            'description' => 'Pengadaan Buku Perpustakaan',
            'payment_type' => 'non_tunai',
        ]);

        // Tombol Cetak (dropdown) tampil di halaman kerja.
        $show = $this->get('/laporan-periode/rpd-pencairan/'.$document->id);
        $show->assertOk();
        $showHtml = (string) $show->getContent();
        $this->assertStringContainsString('rencana/cetak', $showHtml);
        $this->assertStringContainsString('rencana/excel', $showHtml);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/cetak');
        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('TABEL RENCANA BELANJA', $html);
        $this->assertStringContainsString('SD Negeri 318 Bangun Saroha', $html);
        // Kelompok kategori + subtotal seperti halaman kerja.
        $this->assertStringContainsString('1.1 Persediaan', $html);
        $this->assertStringContainsString('Subtotal: Rp 1.800.000', $html);
        $this->assertStringContainsString('1.8 Aset tetap Lainnya', $html);
        $this->assertStringContainsString('Subtotal: Rp 2.000.000', $html);
        // Baris rencana + keterangan sebaris.
        $this->assertStringContainsString('Pembelian ATK dan Konsumsi Rapat', $html);
        $this->assertStringContainsString('2 item anggaran', $html);
        $this->assertStringContainsString('CV Sumber Ilmu', $html);
        $this->assertStringContainsString('900123456789', $html);
        // Rincian item di balik baris rencana.
        $this->assertStringContainsString('Pembelian ATK Kantor', $html);
        $this->assertStringContainsString('5.1.02.01.01.0024', $html);
        $this->assertStringContainsString('Belanja Makanan dan Minuman Rapat', $html);
        $this->assertStringContainsString('Pengadaan Buku Teks Utama', $html);
        // Ringkasan akhir.
        $this->assertStringContainsString('TOTAL RENCANA BELANJA', $html);
        $this->assertStringContainsString('3.800.000', $html);
    }

    public function test_plans_excel_contains_grouped_plans_items_and_letterhead(): void
    {
        $this->attachLetterhead();
        $document = $this->createDocument();
        $this->storePlanViaFlow($document, ['R-ATK' => 100, 'R-KONSUMSI' => 80], [
            'description' => 'Pembelian ATK dan Konsumsi Rapat',
            'payment_type' => 'non_tunai',
            'recipient_account_number' => '900123456789',
            'recipient_account_name' => 'CV Sumber Ilmu',
        ]);
        $this->storePlanViaFlow($document, ['R-BUKU' => 40], [
            'description' => 'Pengadaan Buku Perpustakaan',
            'payment_type' => 'non_tunai',
        ]);

        $response = $this->get('/laporan-periode/rpd-pencairan/'.$document->id.'/rencana/excel');
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'rpd-rencana-').'.xlsx';
        copy($response->baseResponse->getFile()->getPathname(), $path);

        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('Rencana Belanja');
        $this->assertNotNull($sheet);
        // Kop tertanam di baris 1; judul bergeser ke baris 2.
        $this->assertSame(1, $sheet->getDrawingCollection()->count());
        $this->assertSame('TABEL RENCANA BELANJA', $sheet->getCell('A2')->getValue());

        $planRow = null;
        $itemRow = null;
        $categoryRow = null;
        $totalRow = null;
        foreach ($sheet->getRowIterator() as $row) {
            $index = $row->getRowIndex();
            $b = $sheet->getCell('B'.$index)->getValue();
            if ($b === 'Pembelian ATK dan Konsumsi Rapat') {
                $planRow = $index;
            }
            if ($b === 'Pembelian ATK Kantor') {
                $itemRow = $index;
            }
            if ($b === 'Persediaan') {
                $categoryRow = $index;
            }
            if ($b === 'TOTAL RENCANA BELANJA') {
                $totalRow = $index;
            }
        }
        $this->assertNotNull($planRow);
        $this->assertNotNull($itemRow);
        $this->assertNotNull($categoryRow);
        $this->assertNotNull($totalRow);

        // Nomor kategori tipe teks; subtotal berupa rumus atas baris rencana.
        $this->assertSame('1.1', $sheet->getCell('A'.$categoryRow)->getValue());
        $this->assertSame('s', $sheet->getCell('A'.$categoryRow)->getDataType());
        $this->assertStringStartsWith('=', (string) $sheet->getCell('G'.$categoryRow)->getValue());
        $this->assertStringContainsString('G'.$planRow, (string) $sheet->getCell('G'.$categoryRow)->getValue());

        // Baris rencana: jumlah + keterangan sebaris seperti halaman.
        $this->assertSame(1800000.0, (float) $sheet->getCell('G'.$planRow)->getValue());
        $this->assertStringContainsString('2 item anggaran', (string) $sheet->getCell('H'.$planRow)->getValue());
        $this->assertStringContainsString('CV Sumber Ilmu', (string) $sheet->getCell('H'.$planRow)->getValue());

        // Baris item: kode rekening, harga satuan, jlh rencana, total.
        $this->assertSame('5.1.02.01.01.0024', $sheet->getCell('C'.$itemRow)->getValue());
        $this->assertSame(10000.0, (float) $sheet->getCell('E'.$itemRow)->getValue());
        $this->assertSame('100 paket', $sheet->getCell('F'.$itemRow)->getValue());
        $this->assertSame(1000000.0, (float) $sheet->getCell('G'.$itemRow)->getValue());

        // Total berupa rumus atas sel subtotal kategori.
        $this->assertStringStartsWith('=', (string) $sheet->getCell('G'.$totalRow)->getValue());
        $this->assertStringContainsString('G'.$categoryRow, (string) $sheet->getCell('G'.$totalRow)->getValue());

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
