# Modul Laporan Periode

Terakhir diperbarui: **2026-11-28** (`raw-rkas`, branch `main`)

Dokumen ini adalah panduan fitur laporan periode (`/laporan-periode`): generator
internal APP-SPJ untuk cetak browser dan PDF, terpisah dari template Paket SPJ.

Status: **ACTIVE FEATURE GUIDE / PRINT, PDF, DAN EXCEL SOURCE IMPLEMENTED /
VISUAL RUNTIME RVR**. Kontrak teknis modul (registry, scope, boundary data)
berada di `SPJ_PERIODIC_REPORTING.md`. Registry aktual berisi **52 slot**
(bulanan 16 + triwulan 13 + semester 13 + tahunan 10) dari **21 report key**.
Daftar per scope dan key berada di kontrak teknis; dokumen ini menjelaskan
aturan nilai per format yang sudah mempunyai presenter khusus.

## BPK Dinas (REKAP REALISASI PENGGUNAAN DANA BOS model Dinas)

Presentasi `bpk_bos`: kop Dinas + `DATA SEKOLAH` (7 baris) + tabel
`DATA REALISASI KEUANGAN` (NO/KETERANGAN/TANGGAL/MASUK/KELUAR/SALDO: saldo
awal bank+tunai, pendapatan operasional Dana BOS/bunga/lain-lain+Setor Tunai,
belanja operasional a–g, belanja modal KIB A–F, saldo akhir + rincian
bank/tunai) + tanda tangan Mengetahui Kepsek / Dibuat Oleh Bendahara BOS +
catatan pengembalian sisa.

Aturan nilai (diverifikasi sel-per-sel terhadap 6 contoh resmi 2025 TW I–IV,
semester I, tahunan):
- kategori belanja dari KODE_REKENING: perjalanan `5.1.02.04%`, koran
  `5.1.02.02.01.0063`, makan `5.1.02.01.01.0052`, jasa `5.1.02.02.01.0013`/
  `0031`/`5.1.02.02.04%`, pemeliharaan c.2 `5.1.02.03%`, KIB B `5.2.02%`,
  KIB E `5.2.05%`+`5.2.*` lainnya, sisanya persediaan;
- Terima Dana BOS distinct (bukti+tanggal+nominal); Beban Bunga = total bunga;
  Setor Tunai ikut penerimaan bila datanya ada;
- KIB A/C/D/F dan pemeliharaan c.1 selalu kosong (tanpa bukti data);
  BOS Kinerja terisi bila ada baris dananya, selain itu kosong.

Keterbatasan yang dicatat: No. Rekening belum ada field-nya (placeholder);
nominal bunga/setor mengikuti mirror (0 bila ARKAS tak membawa nilai);
label tahap bulanan mengikuti pola ARKAS (`BULAN X TAHUN`); selisih 100rb
Setor Tunai pada contoh TW-I resmi tidak dapat direkonsiliasi dari data
(agregat semester/tahunan yang dipakai acuan memasukkan setor).

Implementasi: `SpjPeriodicReportPrintService::bpkData/bpkBelanjaCategory` +
partial `report-bpk-1.blade.php` (blok BPK dipisah dari `document.blade.php`
pada 2026-10-21; partial lama `bpk-dinas.blade.php` dihapus) + style
`.bpk-dinas-*`. Lebar kolom memakai array yang dapat dikustom lewat
`config('spj.periodic_report_column_widths.bpk_bos')` dengan kunci
`meta`/`table`/`signature` (default di partial), dikunci
`BpkDinasFormatTest`.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Laporan Barang Habis Pakai (BHP) & Belanja Modal / Aset (BMA) (model ARKAS)

Presentasi `item_recap` (`laporan_bhp` + `laporan_bma`, semua scope:
bulanan, triwulan, semester, tahunan) meniru ekspor resmi ARKAS
"REKAPITULASI REALISASI BELANJA DANA BOSP ( BARANG HABIS PAKAI )" /
"( BARANG MODAL / ASET )": judul + label periode (`BULAN : … TAHUN : …`,
`TRIWULAN : …`, `SEMESTER : …`, atau `TAHUN : …`), blok identitas (NPSN,
nama sekolah, desa/kecamatan, kab/kota, provinsi, sumber dana) + kode sudut
`BHP`/`BMA`, tabel per barang 10 kolom (Tanggal, Kode Kegiatan, Kode
Rekening, No. Bukti, ID Barang, Uraian Barang, Jumlah Barang, Satuan, Harga
Satuan, Realisasi), baris `Jumlah` (Rp.), dan tanda tangan `Menyetujui`
Kepala Sekolah + Bendahara bertanggal akhir periode. Kertas A4 landscape.
Kolom Satuan ditambahkan atas permintaan pengguna 2026-11-07 (ekspor
ARKAS aslinya tidak memuatnya).

Aturan nilai (diverifikasi terhadap 18 contoh resmi ARKAS SDN 316 Ranto
Panjang, Jan–Sep 2026; realisasi hanya pada Maret/Juni/September):

- klasifikasi dari `KODE_REKENING` baris kas `BELANJA`: BHP = awalan
  `5.1.02.01.01`, BMA = awalan `5.2.`; rekening lain (jasa `5.1.02.02%`
  dan seterusnya) tidak masuk keduanya;
- konsumsi (makanan/minuman) TIDAK masuk BHP walaupun satu kelompok
  rekening `5.1.02.01.01`: ia bukan barang persediaan. Pembedanya kode
  rekening rincian objeknya, bukan uraian — keluarga makanan/minuman
  `0052` Rapat, `0053` Jamuan Tamu, `0055` pada Fasilitas Pelayanan
  Urusan Pendidikan, `0056` Urusan Kesehatan, `0057` Urusan Sosial,
  `0058` Aktivitas Lapangan (Bagan Akun Standar; selaras kategori
  `makan` pada BPK Dinas). Rincian `0054` Penambah Daya Tahan Tubuh
  bukan makanan/minuman dan tetap barang. Koreksi pengguna 2026-11-07 —
  versi awal laporan ini sempat memasukkan seluruh kelompok; `0055`
  ditemukan dari pengecekan kode oleh pengguna;
- jumlah barang = `VOLUME` baris; harga satuan = `JUMLAH`/`VOLUME` (persis
  penurunan ARKAS pada ekspornya — terverifikasi pada seluruh baris
  contoh); realisasi = `JUMLAH` baris;
- baris anak pajak (`PARENT_ID_KAS_UMUM` terisi + penanda
  `IS_PPN`/`IS_PPH*`/`IS_SSPD`) bukan barang dan dikeluarkan;
- kode kegiatan via rantai yang sama dengan BKU (rapbs_periode → rapbs →
  snapshot `arkas_rkas_items`/`ref_kode`);
- satuan barang dari `SATUAN` payload rapbs_periode baris (rantai
  `ID_RAPBS_PERIODE` yang sama), `-` bila tidak tersedia;
- uraian barang memakai deskripsi item isian manual operator
  (`transaction_items.item_description`, peta overlay yang sama dengan
  BKU — permintaan pengguna 2026-11-07); kosong mengikuti `URAIAN`
  mirror;
- kesesuaian sumber dana mengikuti `kasMatchesFund()` seperti laporan
  mirror lainnya; rentang bulan mengikuti `scopeMonths()` per scope.

Keterbatasan yang dicatat: kolom ID Barang diisi `-` karena data mirror
SPJ tidak membawa kode barang ARKAS (preseden placeholder No. Rekening
pada BPK Dinas).

Implementasi: `SpjPeriodicReportPrintService::itemRecapRows`/
`itemRecapColumns`/`itemRecapData` + partial
`report-item-recap-1.blade.php` (blok sendiri di `document.blade.php`,
generik dikecualikan). Ekspor Excel memakai penulis tabel generik dari
kolom/baris payload yang sama. Lebar kolom dapat dikustom lewat
`config('spj.periodic_report_column_widths.item_recap')` (kunci
`identity`/`table`/`signature`). Dikunci oleh `LaporanBhpBmaTest`.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Lembar Kertas Kerja Unit Kerja (model Dinas)

Presentasi `kertas_kerja` (`kertas_kerja`, scope tahunan, semester,
dan triwulan) meniru
dokumen resmi Dinas "LEMBAR KERTAS KERJA UNIT KERJA" (contoh acuan:
SDN 316 Ranto Panjang TA 2026, total Rp 216.000.000 — seluruh jumlah
hierarki dan split tahapnya cocok dengan aturan di bawah): kop
`PEMERINTAH <kabupaten>` + `TAHUN ANGGARAN`, baris Urusan Pemerintahan
(`1.01 - PENDIDIKAN`) dan Organisasi (`<NPSN> - <NAMA SEKOLAH>`), lalu
dua tabel dan tanda tangan tunggal `Mengetahui, Kepala Sekolah`
bertempat di kecamatan sekolah dan bertanggal 31 Desember tahun
anggaran. Kertas A4 portrait.

Tabel 1 "Rincian Anggaran Pendapatan dan Belanja Unit Kerja" (Kode
Rekening | Uraian | Anggaran | Realisasi | Sisa | %):

- simpul tampilan adalah awalan kode rekening sampai 4 segmen
  (`5`, `5.1`, `5.1.02`, `5.1.02.01`, …); kode daun yang lebih dalam
  digulung ke induk 4 segmennya; nama simpul memakai peta kanonis
  Bagan Akun Standar (fallback nama data mirror);
- anggaran per simpul dari snapshot revisi disahkan terakhir
  (`ArkasMirrorBudgetService::revisions/snapshot`, pola yang sama
  dengan RPD);
- realisasi per simpul dari baris kas `BELANJA` induk per
  `KODE_REKENING` (bruto `JUMLAH`, cocok sumber dana aktif); anak
  pajak dikeluarkan dengan aturan yang sama seperti Laporan BHP/BMA;
- baris `JUMLAH PENDAPATAN`: anggaran = total pagu belanja; realisasi
  = Terima Dana BOS distinct (bukti+tanggal+nominal, pola BPK/rekap
  BOSP) setahun penuh; diikuti baris `JUMLAH BELANJA` dan
  `SURPLUS / (DEFISIT)` (realisasi pendapatan − realisasi belanja).

Tabel 2 "Rencana Pelaksanaan Anggaran Unit Kerja per Tahap" (Uraian |
Anggaran Tahap I/II/Jumlah | Realisasi Tahap I/II/Jumlah) dengan
Tahap I = bulan 1–6 dan Tahap II = bulan 7–12:

- baris mengikuti dokumen asli: `1` Pendapatan, `2.1` Belanja Operasi,
  `2.2` Belanja Modal, `3.1` Penerimaan Pembiayaan, `4.1` Pengeluaran
  Pembiayaan (pembiayaan selalu 0 — tidak ada sumber datanya);
- anggaran per tahap dari pecahan `arkas_mirror_rapbs_periode` per
  semester (koordinat semester, fallback bulan, fallback triwulan);
  baris RKAS tanpa pecahan terkoordinat tidak ikut kolom tahap
  (preseden RPD), sehingga Jumlah tahap adalah jumlah pecahannya dan
  dapat lebih kecil dari pagu tahunan Tabel 1 bila alokasi periode
  mirror belum lengkap;
- anggaran Pendapatan per tahap = total belanja per tahap (anggaran
  berimbang seperti dokumen asli); realisasi Pendapatan per tahap =
  Terima Dana BOS distinct per semester; realisasi belanja per tahap
  dari bulan tanggal transaksi baris kas.

Varian per periode (semester/triwulan): kop menambah baris
`SEMESTER : … TAHUN : …` / `TRIWULAN : … TAHUN : …` dan tanggal tanda
tangan menjadi akhir bulan terakhir periode. Tabel 1 dibatasi pada
periode: anggaran adalah jumlah pecahan periode yang bulannya masuk
cakupan (bukan pagu tahunan), realisasi hanya baris kas pada bulan
cakupan. Tabel 2 membagi periode ke ember sub-periode: semester
menjadi dua triwulannya, triwulan menjadi tiga bulannya (kolom
Anggaran/Realisasi per ember + Jumlah), dengan aturan nilai yang
sama per ember.

Sub-rincian Tabel 1 (keputusan pengguna): di dalam induk
`5.1.02.01` Belanja Barang tampil sub **Belanja Barang Habis Pakai**
dan **Belanja Konsumsi / Makan Minum**; di dalam induk `5.1.02.02`
Belanja Jasa tampil sub **Belanja Honor**, **Belanja Listrik**,
**Belanja Paket Data / Internet**, **Belanja Sewa**, dan **Belanja
Upah**. Kode hierarki tidak berubah — sub adalah penjabaran isi
induk tanpa kode sendiri. Pengelompokan dari NAMA rekening rincian
di bawah induk (kata kunci: `makanan dan minuman`/`makan
minum`/`konsumsi` diperiksa lebih dulu, lalu
`habis pakai`/`pakai habis` atau awalan kelompok BAS
`5.1.02.01.01`; jasa: `honor`, `listrik`, `paket data`/`internet`,
`sewa`, `upah`). Konsumsi juga dikenali dari kode persisnya
`5.1.02.01.01.0052` dan `5.1.02.01.01.0055` (ditetapkan pengguna),
walau nama rekeningnya tidak memuat kata kunci. Sisa yang tidak cocok masuk **Belanja Barang
Lainnya** / **Belanja Jasa Lainnya** agar jumlah sub selalu sama
dengan induknya; sub tanpa nilai tidak ditampilkan. Berlaku untuk
anggaran maupun realisasi di semua varian scope.

Definisi sub-rincian tersimpan di database sekolah pada tabel
`account_hierarchies` sebagai baris definisi (`group_key` terisi,
`account_code` = induk + `#` + group_key, lengkap dengan
`parent_code`, `match_keywords`, `match_codes`, `sort_order`, dan
`check_order`), di-seed oleh
`ArkasReferenceSynchronizationService::seedAccountHierarchy()` pada
setiap sinkron referensi ARKAS dan terlihat di Data Sinkron →
Hierarki Rekening. `SpjPeriodicReportPrintService` membaca definisi
dari tabel itu; bila belum ada (database belum tersinkron),
memakai aturan bawaan `App\Services\KertasKerjaAccountGroups` yang
isinya sama dengan seed.

Definisi dapat dikelola dari halaman **Kelola Sub Kertas Kerja**
(`/laporan-periode/grup-kertas-kerja`, tautan ada di hub Laporan
Periode; controller `KertasKerjaGroupController` merender helper
`crud_bantu()` dari `laravel-tabel-form-helper`; mutasi khusus
Administrator): tambah/ubah/hapus definisi dan kembalikan ke bawaan.
Seed saat sinkron hanya menyisipkan definisi yang belum ada
(`KertasKerjaAccountGroups::seedMissing()`), sehingga hasil
pengelolaan pengguna tidak tertimpa sinkron berikutnya.

Implementasi: `SpjPeriodicReportPrintService::kertasKerjaData/
kertasKerjaColumns/kertasKerjaRows/kertasKerjaAccountNames` + partial
`report-kertas-kerja-1.blade.php`. Ekspor Excel memakai penulis tabel
generik dari baris Tabel 1. Lebar kolom dapat dikustom lewat
`config('spj.periodic_report_column_widths.kertas_kerja')` (kunci
`rincian`/`tahap`/`signature`). Dikunci oleh `KertasKerjaReportTest`.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Pilihan Sumber Dana (Multi-Pilih)

Seluruh laporan pada modul ini dapat dibuat untuk **satu atau
beberapa sumber dana sekaligus** (permintaan pengguna 2026-11-28:
ada sekolah dengan lebih dari satu jenis penerimaan pada tahun yang
sama, misalnya BOSP Reguler + BOS Kinerja). Sekolah dan tahun
anggaran tetap mengikuti konteks aktif dan bersifat wajib; yang
dipilih hanyalah sumber dananya.

- Halaman `/laporan-periode` menampilkan kotak centang **Sumber
  Dana** bila tahun aktif memiliki lebih dari satu sumber dana
  (daftar dari baris `FiscalYear` pada nomor tahun yang sama).
  Pilihan awal = sumber dana konteks aktif. Pilihan diteruskan ke
  tautan Cetak/PDF/Excel sebagai parameter `dana[]` dan ikut
  tercantum pada URL Livewire (`dana`).
- Tanpa parameter `dana`, perilaku persis seperti sebelumnya:
  konteks aktif (sekolah + tahun + sumber dana aktif).
- Pilihan disanitasi di `SpjPeriodicReportUseCase::fundSelection()`:
  hanya sumber dana yang memiliki tahun anggaran pada tahun aktif
  yang diterima; pilihan kosong/tidak sah jatuh ke sumber dana
  aktif.
- Penggabungan berlaku konsisten di semua lapisan: transaksi use
  case difilter `fiscal_year_id` + `fund_source_id` milik sumber
  dana terpilih; agregat mirror memakai `kasMatchesFunds()` (baris
  kas tanpa `ID_REF_SUMBER_DANA` tetap lolos, pola lama); snapshot
  anggaran digabung per sumber dana dari revisi disahkan terakhir
  masing-masing (`budgetRowsForSelectedFunds()`).
- Kop dokumen menampilkan label gabungan, misalnya
  `BOSP Reguler + BOS Kinerja`, pada baris Sumber Dana (dan baris
  dana Tabel 1 Lembar Kertas Kerja).
- Konteks tenant aplikasi tidak berubah: `ActiveSpjContext` tetap
  sekolah + tahun + satu sumber dana aktif; pilihan ini hanya
  berlaku per pembuatan laporan.

Dikunci oleh `PeriodicReportFundSelectionTest` (opsi + sanitasi,
ringkasan transaksi lintas dana, gabungan Kertas Kerja).

## Buku Pembantu Pajak (dimodelkan dari BKP-PAJAK ARKAS)

Presentasi `tax` (`buku_pembantu_pajak`, scope bulanan) mengikuti contoh resmi
`BKP-PAJAK` ARKAS dengan adaptasi data operator:

- **Header ala BKU**: blok identitas sekolah (NPSN, nama, alamat, desa,
  kecamatan, kab/kota, provinsi) + blok meta (sumber dana, tahun, periode,
  tanggal periode, jumlah transaksi), judul `BUKU PEMBANTU PAJAK` dengan
  subjudul `BKU - PAJAK`, serta blok tanda tangan `Menyetujui` Kepala Sekolah
  dan Bendahara. Tidak ada paragraf penutup saldo seperti BKU.
- **Uraian dari operator**: kolom Uraian memakai `payment_description` paket
  operator, fallback ke uraian sumber ARKAS/BKU bila kosong.
- **Kolom Siplah**: `Ya`/`Tidak` dari flag mirror `is_siplah` per transaksi.
- Nilai PPN/PPh/SSPD mengikuti agregat mirror `sourceValue()` yang sama dengan
  halaman `/pajak` (termasuk aturan dedup bayangan backfill), sehingga angka
  laporan selalu konsisten dengan layar.

Implementasi: `SpjPeriodicReportPrintService::taxColumns/taxRows` +
`periodic-reports/partials/document.blade.php` (cabang `tax`).
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Export Excel

Semua report key pada registry dapat diekspor melalui route internal
`/laporan-periode/{scope}/{report}/excel`. Workbook dibuat dari payload yang
sama dengan cetak/PDF dan memiliki sheet `Ringkasan` serta `Laporan`.
Presenter khusus yang ditulis ke bentuk tabel Excel masing-masing:
`rekap_bosp`, `bos_a1`, `bpk_bos`, `k7b`, `k7c`, `k7`, `k2`, `rpd`, dan
`sptjm`. Presenter lain memakai tabel generik dari kolom/baris payload.

## Buku Pembantu Kas (bentuk BKU, sisi tunai)

Presentasi `cash_ledger` (`buku_pembantu_kas`) memakai ulang mesin BKU dengan
bentuk yang sama: blok identitas sekolah + meta periode, tabel ledger 8 kolom
(Tanggal, Kode Kegiatan, Kode Rekening, No. Bukti, Uraian, Penerimaan,
Pengeluaran, Saldo), paragraf penutup saldo, dan tanda tangan `Menyetujui`.

Perbedaan dari BKU: hanya baris sisi tunai (Saldo Awal Tunai, Pergeseran
Tunai, Kas Keluar, pasangan Terima/Setor pajak); saldo berjalan dan penutup
hanya kas tunai (judul `BUKU PEMBANTU KAS`, tanpa split bank); kertas folio
landscape sama seperti BKU. Baris bank (Saldo Awal Bank, Terima Dana BOS,
Kas Keluar Non Tunai, Tarik Tunai) tidak tampil.

Implementasi: `SpjPeriodicReportPrintService::bkuLedgerRows(..., $cashOnly)`
+ cabang `cash_ledger` di `document.blade.php`.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Dedup bayangan backfill pajak + fallback uraian BKU

`spj:backfill-mirror-from-local` menulis baris `MIG-T-*` (tanpa
`REK_BKU`/uraian) untuk shortfall pajak. Setelah sinkronisasi
susulan membawa baris PAJAK kanonis yang sama (bukti + jenis +
nominal sama), baris bayangan itu tampil sebagai baris kembar
beruraian kosong dengan nominal `0/0` (kasus nyata 10208183 TW1
2026: `BPU07`–`BPU22`). `bkuDedupBackfillTax()` membuang bayangan
yang sudah dilengkapi baris kanonis (kunci sama seperti dedup
`ArkasMirrorResolver::transactionSource`); shortfall murni ditulis
ulang sebagai `Terima … (data lokal)` agar tetap terhitung dan
terbaca asalnya.

Pelengkap: `REK_BKU` varian `Sisa` dinormalisasi ke bentuk dasarnya
(`bkuBaseRek`) untuk grup/hitung; `Bunga Bank` dihitung sebagai
penerimaan sisi bank dan `Pajak Bunga` sebagai pengeluaran sisi bank
(sebelumnya keduanya `0/0` walau mirror membawa nominal); uraian
memakai `URAIAN`, fallback `URAIAN_PAJAK`, lalu `REK_BKU`; parent grup
memakai payment/uraian non-kosong pertama segrup (bukan baris pertama
buta) sehingga tidak ada lagi sel uraian kosong berupa
`<strong></strong>`.

## Rekapitulasi Pengeluaran Dana BOS (model ARKAS resmi)

Presentasi `rekap_bosp` (`rekapitulasi_pengeluaran_dana_bos`, semua scope
berperiode + tahunan) meniru laporan ARKAS: judul + rentang tanggal +
label tahap/bulan, blok identitas (NPSN, sekolah, kecamatan, kab/kota,
provinsi, sumber dana), grid 7 SNP × 12 sub program + baris/kolom JUMLAH,
footer saldo (periode sebelumnya, penerimaan, penggunaan, akhir saldo),
tanda tangan Menyetujui Kepsek + Bendahara/Penanggungjawab.

Pemetaan sel dari kode kegiatan baris mirror: segmen program → baris SNP,
segmen kedua → kolom sub program (`BospRekapStandardMapper`; peta program
diverifikasi terhadap uraian `ref_kode` 2026). Nilai sel = jumlah BELANJA.
Penerimaan = Terima Dana BOS distinct (bukti+tanggal+nominal, karena ARKAS
mendupilkasi baris terima per revisi anggaran). Saldo sebelumnya = year to
date sebelum periode. Aktivitas di luar grid resmi tidak masuk sel.

Batasan Blade/Livewire: hindari kurung bersarang di dalam direktif pada
partial ini (mis. `@foreach(range(...) ...)`) — precompiler marker Livewire
gagal menokennya dan writ chunk mentah hingga ParseError; pindahkan ke blok
`@php...@endphp` atau variabel service.

Implementasi: `SpjPeriodicReportPrintService::rekapBospData/Title` +
partial `report-rekap-bosp-1.blade.php` (dipisah dari `document.blade.php`
pada 2026-10-21) + cabang `rekap_bosp` di `document.blade.php`.
Kertas: **A4 landscape** (`rekap_bosp` masuk daftar landscape pada
`SpjPeriodicReportPrintService::orientation()`; permintaan pengguna
2026-10-21), sehingga grid 7 SNP × 12 sub program tidak terpotong. Dikunci
oleh `RekapBudgetRealizationTest` (payload `orientation`/`paper` + CSS
`size: A4 landscape;` pada rute cetak).
Lebar kolom memakai array yang dapat dikustom:
`config('spj.periodic_report_column_widths.rekap_bosp')` dengan kunci
`no`/`standar_nasional`/`sub_program`/`jumlah` (kolom grid),
`identity` (blok identitas), dan `meta` (blok saldo); kunci yang tidak
diisi memakai default di partial `report-rekap-bosp-1.blade.php`.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Format BOS A-1 (rekapitulasi resmi per 8 program)

Presentasi `bos_a1` (`bos_a1`, scope bulanan/triwulan; Fase 1) meniru Formulir BOS
A-1: judul + `PERIODE TANGGAL : 01 JANUARI - 31 MARET 2024` + kotak Format
BOS A-1, blok identitas (NPSN, sekolah, desa/kecamatan, kab/kota, provinsi,
sumber dana), grid 8 program × (Belanja Pegawai | Barang dan Jasa | 3 kolom
Belanja Modal | TOTAL) + baris TOTAL, sel nol sebagai `-`, tanda tangan
Menyetujui Kepsek + `{desa}, {tanggal akhir periode}` / Bendahara /
Pemegang Kas. Orientasi landscape folio; Excel menulis grid + baris TOTAL.

Format nominal (2026-10-21, dikonfirmasi pengguna): sel uang A-1 dirender
tanpa prefix `Rp ` (`report-a1-2.blade.php`, `$a1Money`), sehingga nilai
tampil `1.000.000` dan sel nol tampil `-`; satuan rupiah tidak diulang per
sel. Excel tetap menulis angka numerik dengan format ribuan
(`formatMoneyRange`).

Aturan grid terverifikasi terhadap keluaran resmi TW IV 2024 (seluruh angka
cocok per baris): baris = segmen pertama kode kegiatan 01–08
(`BospRekapStandardMapper::a1RowForActivity`); kolom Pegawai = sub-program
12 honorarium (`a1IsHonor`) — aturan prefix rekening `5.1.01.*` DITOLAK bukti
(tidak ada baris `5.1.01.*`, honor tercatat `5.1.02.02`); selainnya Barang
dan Jasa dari `gross_amount`.

Pemisahan Belanja Modal memakai kode rekening (ditetapkan 2026-10-20 atas
laporan pengguna bahwa rincian belanja modal selalu 0): `5.2.02.*` →
Peralatan dan Mesin, `5.2` lainnya (mis. `5.2.05.*` buku/aset tetap lainnya)
→ Aset Tetap Lainnya BOS, dan keduanya menambah kolom Jumlah Modal. Baris
modal nyata umumnya berkegiatan `02.34.*` atau `05.08.*`, sehingga aturan
berbasis kode kegiatan `05.02.*` milik implementasi sebelumnya salah kolom
(dan hanya kebetulan benar untuk buku pada contoh TW I 2026). Bila kode
rekening kosong, dipakai fallback lama: kegiatan `05.02.*` atau uraian
mengandung "buku" dianggap Aset Tetap Lainnya. Transaksi di luar 01–08
tercatat `unmapped` pada payload (tidak masuk grid agar TOTAL = jumlah
baris).

Implementasi: `SpjPeriodicReportPrintService::bosA1Data/Title`,
`SpjPeriodicReportExcelService::writeBosA1`, cabang `bos_a1` di
`document.blade.php` (header, tabel, signature khusus).
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## Laporan BPK Format BOS

Paket `bpk_bos` tersedia pada scope bulanan, triwulan, semester, dan tahunan.
Laporan dibuat langsung dari mirror `kas_umum`, sehingga pengguna tidak perlu
mengunggah workbook Excel. Presentasi internalnya merangkum saldo awal,
penerimaan dana BOS, belanja operasional, belanja modal/aset, dan saldo akhir.

Belanja dikelompokkan berdasarkan kode/nama rekening dan uraian sumber. Kode
rekening `5.2` serta uraian yang mengandung indikator aset diperlakukan sebagai
belanja modal; belanja lainnya dipetakan ke kategori operasional yang tersedia.
Hasil dapat dibuka melalui cetak browser atau PDF dari halaman Laporan Periode.
Format ini adalah laporan internal APP-SPJ yang perlu dicocokkan dengan bukti
fisik dan format resmi instansi sebelum ditandatangani.

## Register Penutupan Kas K7B + Berita Acara Pemeriksaan Kas K7C (2026-10-07)

Presentasi `k7b`/`k7c` (scope bulanan) mengikuti formulir resmi BOS-K7B/K7C:
K7B memuat tanggal penutupan + penutup kas + penutupan lalu, Total
Penerimaan (D) / Pengeluaran (K) / Saldo Buku (A) dari ledger BKU periode
yang sama, rincian pecahan uang kertas/logam sebagai baris isian manual
(tidak tersedia di mirror), saldo bank dari BKU, Perbedaan (A-B), dan
tanda tangan Yang diperiksa Bendahara + Yang Memeriksa Kepsek. K7C memuat
narasi pemeriksaan (nomor SK memakai placeholder manual), rincian
uang kertas+logam / saldo bank / surat berharga, jumlah, saldo BKU,
selisih, dan tanda tangan Bendahara + Kepsek.

Implementasi: `SpjPeriodicReportPrintService::k7bData/k7cData`, cabang
`k7b`/`k7c` di `document.blade.php`, `SpjPeriodicReportExcelService::
writeK7b/writeK7c`. Status visual/runtime: RVR sampai QA browser/PDF
aktual dijalankan.

## RPD BOS (2026-10-16)

Presentasi `rpd` (`rpd_bos`, scope bulanan/triwulan/semester) mengikuti contoh
resmi RINCIAN PENGGUNAAN DANA BOS: kop identitas + kotak "RPD", tabel
No | Kode Program | Uraian | Rincian Perhitungan (Vol/Satuan/Tarif) |
Jumlah | kolom bulan triwulan berjalan, hierarki I Program Sekolah → 8
program (01.–08.) → sub-program → kegiatan → item, footer Sub Total I/II
+ JUMLAH TOTAL, dan tanda tangan Mengetahui/Kepala Sekolah/Bendahara.
Landscape folio; Excel mengikuti struktur yang sama.

Aturan nilai: baris diambil dari snapshot revisi disahkan terakhir
(`ArkasMirrorBudgetService::revisions/snapshot`) dan hanya baris dengan
pagu tahunan > 0 serta program 01–08 yang masuk grid. Baris yang jumlah
periode terpilihnya 0 (tidak teralokasi di triwulan itu) tidak
ditampilkan, dan `has_data` hanya benar bila ada baris tampil. Kolom
bulan memakai realisasi BELANJA `arkas_mirror_kas_umum` per `ID_RAPBS`
(tautan `ID_RAPBS_PERIODE` → `rapbs_periode.ID_RAPBS`, fallback
`ID_RAPBS` langsung).

Jumlah/Vol/Satuan/Tarif mengikuti periode terpilih (2026-10-20):
`JUMLAH` dan volume dijumlahkan dari pecahan
`arkas_mirror_rapbs_periode` yang `__MONTH_NUMBER`-nya berada di rentang
bulan triwulan terpilih (atau `__QUARTER_NUMBER` cocok); satuan/tarif
diambil dari pecahan pertama yang terisi. Baris yang punya pecahan
periode terkoordinat tetapi tidak teralokasi di periode terpilih
berjumlah 0 dan tidak ditampilkan — bukan angka tahunan. Payload tahunan
`arkas_mirror_rapbs`
(`JUMLAH`, `VOLUME_TOTAL`/`VOLUME`, `SATUAN`/`UNIT`, `HARGA_SATUAN`)
hanya dipakai sebagai fallback bila baris sama sekali tidak punya
pecahan periode terkoordinat.

Implementasi: `SpjPeriodicReportPrintService::rpdData/rpdRealization/
rpdQuarterSums`, cabang `rpd` di `document.blade.php`,
`SpjPeriodicReportExcelService::writeRpd`.

Kolom per scope (2026-10-21): `rpd_bos` kini juga terdaftar pada scope
semester. Kolom periode mengikuti scope: triwulan → kolom **bulan**
(triwulan berjalan), semester → kolom **triwulan**. RPD Semester I
memakai kolom Triwulan I & II, RPD Semester II memakai kolom Triwulan
III & IV, sehingga Sub Total/jumlah baris per kelompok triwulan
(`quarters`) tersedia pada mode semester. Baris tetap ditampilkan hanya
bila jumlah periode terpilihnya tidak nol; payload mencakup `columns`
(`quarter`|`month`), `quarter_names`, dan `period_row_label`
(`SEMESTER`/`TRIWULAN`) yang dipakai baik oleh cetak maupun Excel.

Scope bulanan (2026-10-24): `rpd_bos` kini juga terdaftar pada scope
bulanan. Kolom realisasi hanya bulan terpilih (`month_names` satu bulan),
baris identitas menjadi `BULAN` dengan label nama bulan dan
`month_range` `BULAN <NAMA> <TAHUN>`. Pencocokan pecahan alokasi pada
scope bulanan memakai preseden bulan: pecahan berkoordinat bulan
(`__MONTH_NUMBER` > 0) hanya cocok pada bulannya sendiri; pecahan yang
hanya berkoordinat triwulan (bulan 0) cocok per triwulan yang memuat
bulan terpilih. Dikunci oleh `RpdBosReportTest::test_rpd_monthly_*`.

Catatan regresi (2026-10-24, temuan data nyata sekolah 10260756):
pencocokan awal memakai OR bulan/triwulan seperti scope lain, padahal
resolver selalu menurunkan `__QUARTER_NUMBER` dari bulan pecahan —
akibatnya RPD bulan 4 dan bulan 6 sama-sama menjumlah seluruh pecahan
TW II (Apr+Mei+Jun) pada kolom Jumlah sehingga hasil antarbulan tidak
konsisten. Preseden bulan di atas memperbaikinya; scope triwulan dan
semester tidak berubah. Dikunci oleh
`RpdBosReportTest::test_rpd_monthly_allocation_matches_only_its_own_month_fraction`.

Catatan regresi (2026-10-21): perulangan pecahan periode di `rpdData`
memakai nama variabel `$period` sehingga menimpa parameter scope/period;
akibatnya data nyata yang sudah punya koordinat periode (pecahan bulan)
jatuh kembali ke kolom bulan meskipun scope semester. Variabel perulangan
kini bernama `$periodRow`, dan `$totals` diinisialisasi sebelum cabang
sumber dana sehingga laporan tetap terbentuk saat sumber dana belum
terpilih. Keduanya dikunci oleh `RpdBosReportTest`
(`..._when_rows_carry_period_coordinates` dan
`..._without_fund_source_renders_empty_quarter_grid`).

## RPD Pengajuan Pencairan (format Dinas, 2026-11-28)

Dokumen tersimpan untuk mengajukan pencairan dana BOSP ke dinas,
meniru format Excel "FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS"
(contoh terisi SDN 318 Bangun Saroha TW III 2026). Berbeda dari
RPD BOS di atas yang tercetak langsung dari cermin, dokumen ini
**disusun operator** lewat alur Rencana Belanja berikut (dirancang
pengguna, 2026-11-28):

1. Klik **Tambah** → pemilih item belanja menampilkan kolom Item
   Anggaran, Kategori, Sisa, Harga Satuan, Jlh Rencana, Total.
   Operator mengisi Jlh Rencana; Total = volume × harga satuan
   RKAS (item tanpa harga satuan diisi jumlah langsung).
2. Klik **Masukkan ke Rencana** → form item terpilih (bentuk
   tabel) dengan isian: **Rincian Belanja** (manual — satu
   pembelian dapat menggabungkan beberapa item anggaran),
   **No. VA / Rekening** (manual), **Nama Rekening Penerima**
   (manual), **Cara Bayar** (Tunai / Non Tunai), **Jumlah**
   (otomatis dari item terpilih, hanya-baca).
3. Klik **Simpan** → baris tersimpan pada **tabel rencana**
   dokumen; ulangi dari langkah 1 untuk baris berikutnya.

**Sumber item (aturan revisi, keputusan Wilda 2026-11-29):**
pemilih item membaca revisi RKAS terakhir menurut `LAST_UPDATE`
dengan `is_delete = 0`, **tanpa syarat pengesahan** — aturan lama
yang hanya membaca revisi yang sudah disahkan dihapus. Alasan:
beberapa item hanya salah nomor rekening dan masih berjenis belanja
yang sama, sehingga koreksinya harus terbaca sebelum pengesahan
ulang. Definisi ini dipakai bersama lewat
`ArkasMirrorBudgetService::latestRevisionId()` (penentu seri:
`CREATE_DATE`); laporan berkala resmi (Kertas Kerja dkk. di
`SpjPeriodicReportPrintService`) tetap memakai revisi disahkan
terakhir. Agar revisi hasil edit terdaftar, sinkron kanonis
("Sinkron Semua ARKAS") sejak 2026-11-29 ikut me-mirror baris
`anggaran` ke `arkas_mirror_anggaran`.

Aturan kelayakan (dihitung `RpdDisbursementService`, semantik sama
dengan `rpdData()`/`rpdRealization()` laporan RPD BOS):

```text
tersedia = rencana triwulan − realisasi BKU triwulan (BELANJA)
           − alokasi baris rencana lain (dokumen mana pun pada
             tahun + sumber dana sama, bulan beririsan; rencana
             yang sedang diubah dikecualikan dari klaimnya sendiri)
```

Item habis (tersedia ≤ 0) tampil paling belakang pada pemilih
dan tidak dapat dipilih; total alokasi per item tidak boleh
melebihi tersedia (divalidasi ulang pada tahap form maupun
simpan — total selalu dihitung server dari volume × harga
satuan, bukan dipercaya dari request). Menghapus baris
rencana/dokumen membebaskan alokasinya.

**Validasi item rencana vs ARKAS (permintaan Wilda
2026-11-29):** halaman kerja membandingkan snapshot item yang
sudah tersimpan (`rpd_items`) dengan baris yang sama pada
revisi ARKAS terakhir (aturan `latestRevisionId()` yang sama
dengan pemilih), dihitung live setiap halaman dibuka
(`RpdDisbursementService::validatePlanItems()` — snapshot
dimuat sekali, dipetakan di memori). Kunci pencocokan
berurutan: ID_RAPBS persis; identitas pos kode rekening +
uraian (revisi ARKAS memberi ID_RAPBS baru per revisi);
uraian saja (menangkap perubahan kode rekening) — bila
beberapa baris cocok, dipilih yang paling sedikit
perbedaannya. Jenis perbedaan yang dideteksi: item tidak lagi
ditemukan; kode rekening berubah; harga satuan berubah;
rencana ARKAS pada bulan cakupan berubah (volume dan/atau
jumlah); jumlah rencana item kini melebihi rencana ARKAS
terbaru. Tampilan compact (keputusan Wilda 2026-11-29):
badge kecil "N item berbeda dari ARKAS" pada judul Tabel
Rencana Belanja + icon button peringatan pada baris rencana
dan pada sel item di rincian, yang membuka modal berisi
jenis perbedaan dan nilai di rencana vs di ARKAS — tanpa
banner dan tanpa baris tambahan. Validasi hanya peringatan
visual; tidak memblokir simpan, ubah, hapus, cetak, maupun
ekspor.

**Isian kebutuhan berpola ribuan (permintaan Wilda
2026-11-29):** isian RKAS per bulan pada panel Kepala Dokumen
tampil dan diisi dengan pemisah ribuan (`1.000.000`),
mengikuti pola `accounting()`/`parseAccounting()` halaman SPJ
(`Intl.NumberFormat` id-ID, rata kanan monospace). Nilai yang
terkirim dan tersimpan tetap angka murni: skrip halaman
melepas pemisah saat formulir dikirim dan server
(`updateHeader`) menormalisasi ulang sebelum validasi,
sehingga angka murni tanpa pemisah juga tetap diterima.

Struktur:

- Tabel DB sekolah: `rpd_documents` (kepala: label triwulan
  bebas, bulan awal 1/4/7/10, kebutuhan RKAS per bulan yang
  DIBEKUKAN saat dibuat dan dapat disunting/disegarkan, tempat +
  tanggal tanda tangan; migrasi `2026_11_28_000002`),
  **`rpd_plans`** (baris Rencana Belanja yang tersimpan dan
  tercetak: rincian manual, kategori, cara bayar, kolom oranye
  penerima, jumlah = kalkulasi item) dan `rpd_items` (alokasi
  item anggaran di balik satu baris rencana: snapshot
  rencana/realisasi + volume + satuan + harga satuan + total
  alokasi; migrasi `2026_11_28_000003`), `rpd_recipients`
  (ingatan nama penerima → nomor rekening terakhir).
- Kategori dinas 1.1–1.8 dipetakan per ITEM dari kode rekening +
  nama: konsumsi (kode persis 5.1.02.01.01.0052/0055 atau kata
  kunci, diperiksa sebelum Persediaan), Perjalanan Dinas
  5.1.02.04, Pemeliharaan 5.1.02.03, KIB B 5.2.02, KIB E 5.2.*,
  Utilitas (5.1.02.02 berkata kunci listrik/koran/telepon/
  internet/dll, sebelum Jasa Kantor), Jasa Kantor (sisa 5.1.02.02
  + 5.1.01), sisanya Persediaan. Kategori BARIS rencana =
  kategori bersama itemnya bila seragam; bila campuran, kategori
  item beralokasi terbesar. Bawaan cara bayar baris: kategori
  Konsumsi = Tunai, lainnya Non Tunai (dapat diubah di form).
- Halaman kerja menampilkan strip **RKAS Triwulan − Rencana
  Belanja = Sisa Belum Direncanakan** (plus Tunai/Non Tunai);
  daftar dokumen menampilkan kolom RKAS / Rencana / Sisa per
  dokumen. Baris judul kelompok kategori 1.1–1.8 pada Tabel
  Rencana Belanja berlatar sedikit lebih gelap
  (`--ui-surface-soft`, sama untuk semua kategori) agar berbeda
  dari baris item di bawahnya, dan baris rencana memakai
  `baris-rencana py-1` (keputusan Wilda 2026-11-29).
- Keluaran: cetak Blade meniru tata letak format dinas (baris
  yang tercetak adalah baris rencana; rekap 1.9–1.16 dan
  Tunai/Non Tunai dihitung dari cara bayar per baris, bukan
  dikunci per kategori seperti Excel aslinya) dan ekspor xlsx
  satu sheet dengan tata letak sama, total sebagai rumus Excel,
  dan kolom E/F baris rincian berisian oranye `FFC000` persis
  penanda input pada format dinas. Kolom tanda tangan
  dikosongkan; yang tercetak hanya nama + NIP Kepala Sekolah dari
  profil sekolah. **Kop surat** sekolah dari pengaturan
  (`letterhead_path`, unggahan di Pengaturan Sekolah) tampil di
  bagian atas cetakan (gambar data-URI, pola `SpjPdfService`)
  dan tertanam sebagai gambar selebar kolom A:H pada baris 1
  Excel (pola `SpjTemplateService::fillExcelLetterhead`) —
  seluruh isi Excel bergeser satu baris dan rumus mengikuti;
  tanpa kop terunggah, cetak dan Excel persis seperti
  sebelumnya (permintaan Wilda 2026-11-29). Selain keluaran
  format dinas tersebut, tombol **Cetak** di sebelah tombol
  Tambah pada Tabel Rencana Belanja (dropdown
  `x-ui.action-menu`, permintaan Wilda 2026-11-29)
  menyediakan keluaran **Tabel Rencana Belanja persis seperti
  halaman kerja** — berkelompok per kategori 1.1–1.8 dengan
  subtotal, baris rencana beserta keterangan sebaris (jumlah
  item, cara bayar, penerima, nomor rekening), rincian item
  di baliknya, urutan mengikuti `sort_order` hasil seret —
  dalam dua bentuk: cetak HTML (`rencana/cetak`, tampilan
  `print-plans`) dan Excel satu sheet "Rencana Belanja"
  (`rencana/excel`, `RpdDisbursementExcelService::
  exportPlans()`; subtotal/total/Tunai-Non Tunai sebagai
  rumus, nomor kategori tipe teks). Keduanya memakai kop
  surat yang sama dan tidak mengubah keluaran format dinas.
- Rute di bawah `/laporan-periode/rpd-pencairan` (nama
  `spj.periodic-reports.rpd.*`; langkah form rencana:
  `POST {id}/rencana/form`, simpan `POST {id}/rencana`, ubah
  `GET|POST {id}/rencana/{planId}`), tautan dari hub Laporan
  Periode. Konteks dokumen selalu tahun anggaran + sumber dana
  aktif; dokumen di luar konteks aktif menjawab 404. Mutasi
  mencatat `OperationalAuditService`.
- Bukti: `RpdDisbursementTest` 11 tes / 140 assertions (kandidat
  & sisa & volume/harga, snapshot kebutuhan, alur gabungan item
  menjadi satu baris manual, tolak total berlebih, klaim lintas
  rencana/dokumen, ubah rencana tanpa terhalang klaim sendiri,
  mode jumlah langsung, info RKAS−Rencana di halaman, cetak,
  ekspor Excel, isolasi konteks) + QA render lokal (dump HTML →
  screenshot Chromium: pemilih, form item terpilih, tabel
  rencana; total hidup pemilih terverifikasi). Pemeriksaan
  visual di PC pengguna (browser nyata + data ARKAS asli) tetap
  RVR. Tambahan 2026-11-29: `RpdPlanValidationTest` 4 tes
  (bersih tanpa penanda; qty/harga/kode berubah + item hilang
  terdeteksi lintas revisi; penanda compact + modal tampil;
  simpan tidak terblokir) dan 2 tes kop surat pada
  `RpdDisbursementTest` (cetak menampilkan gambar kop; Excel
  menanam gambar + menggeser baris/rumus), plus QA visual
  lokal pada data cadangan nyata (keadaan bersih, keadaan
  berbeda, modal terbuka, cetak berkop).

## Format dengan presenter generik

Beberapa report key belum mempunyai formulir resmi khusus dan memakai
presenter data yang sudah tersedia:

- `rekap_belanja_modal_barang_jasa`, `rekap_bmd`, dan
  `rekap_belanja_dana_bos` → `account_summary` (kolom No, Kode/Nama
  Rekening, jumlah transaksi, bruto, pajak, realisasi netto);
- `lampiran_berita_acara_rekonsiliasi` → `transaction_recap` (rincian
  transaksi: tanggal, bukti, kegiatan, rekening, uraian, bruto, pajak,
  netto);
- `berita_acara_rekonsiliasi` → `statement` dengan narasi rekonsiliasi
  periode;
- `buku_pembantu_bank` → `bank_ledger` (ledger BKU sisi bank).

Untuk format-format ini, bentuk dan rumus resmi tetap RVR dan harus
mengikuti kontrak template/formula yang disepakati kemudian.

## Format K7 (Formulir BOS-K7 resmi, 2026-10-12)

Presentasi `k7` (`format_k7`, bulanan/triwulan/semester/tahunan):
"Realisasi Penggunaan Dana Tiap Jenis Anggaran" mengikuti formulir
resmi (struktur dibandingkan terhadap contoh TW II 2025): kop
identitas sekolah + kotak "Formulir Bos-K7", tabel 9 kolom (No. Kode
| Uraian Kegiatan | Jumlah | Rutin | BOS Pusat/Provinsi/Kab-Kota |
Bantuan Lain | Sumber Pendapatan Lainnya), hierarki A (penerimaan: saldo awal, rutin,
BOS, bantuan lain, sumber pendapatan lainnya, total) → B/I
(Program Sekolah: 8 program → sub-program → kegiatan dari kode
kegiatan transaksi) → II (total penggunaan) → C (sisa = I-II),
dan tanda tangan Komite Sekolah + Kepsek + Bendahara (+ tempat/
tanggal). Warna baris: header krem `#f2f1eb`, baris A/B/I abu
`#d9d9d9`, program pink `#ffd6d6`, sub-program hijau `#d4ffd4`.

Rendisi print saat ini memakai nomor kolom berurutan 1–9, lebar tabel
fixed, angka kolom dan kode rata tengah, font nominal 7px, serta
orientasi portrait kertas A4. Contoh resmi yang menjadi acuan sebelumnya
memiliki label kolom 1,2,3,4,5,8,9,10,11 dan orientasi landscape folio;
kesesuaian visual rendisi terbaru terhadap formulir resmi belum
diverifikasi dan tetap RVR.

Nominal penggunaan memakai `gross_amount` seperti A-1; kolom sumber
dana mengikuti nama fund source aktif (`k7FundColumn`, default
Pusat untuk BOSP/BOS Reguler). Transaksi tanpa kode kegiatan 01–08
dilaporkan sebagai unmapped (tidak masuk JUMLAH).
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

Scope bulanan (2026-10-24): `format_k7` juga terdaftar pada scope
bulanan; penerimaan dan penggunaan dihitung dari bulan terpilih saja
(aturan penerimaan BOS = Tahap/2 tetap hanya berlaku scope triwulan).
Dikunci oleh `FormatK7MonthlyReportTest`.

Implementasi: `SpjPeriodicReportPrintService::k7Data/k7Title/
k7PeriodQualifier/k7FundColumn/k7Receipts/k7UsageHierarchy`,
`BospRekapStandardMapper::k7Programs/k7SubProgramLabel`, cabang `k7`
di `document.blade.php` + `document-styles.blade.php`,
`SpjPeriodicReportExcelService::writeK7/styleK7Header`.

## Format BOS K-2 (2026-10-16)

Presentasi `k2` (`format_k2`, scope bulanan/triwulan/semester): "RENCANA KEGIATAN
DAN ANGGARAN SEKOLAH ( RKAS )" mengikuti formulir resmi (terverifikasi
terhadap contoh TW I 2026 SDN 316 Ranto Panjang): kop identitas
sekolah + kotak "Format BOS K-2", tabel No | Uraian | Jumlah (dalam
Rp) | Triwulan (I–IV) dengan baris "I Program Sekolah" → 1.1–1.8
(8 program resmi) → JUMLAH, dan tanda tangan Komite Sekolah + Kepala
Sekolah + Bendahara (+ tempat/tanggal). Landscape folio. Bagian
"II Belanja Lainnya"/"2.1" dihapus dari cetak/PDF dan Excel
(2026-10-20).

Data anggaran per program per triwulan dari
`RkasReportService::build('tahunan')` — baris level `program` membawa
rincian `tw` 1–4 dari periode mirror ARKAS; baris program dipetakan ke
1–8 via `BospRekapStandardMapper::a1RowForActivity()`. Bila mirror
belum punya rincian periode, total tahunan ditampilkan di kolom
triwulan berjalan dan nol di lainnya (keterbatasan tercatat di
PHPDoc `k2Data()`).

Kolom kumulatif (2026-10-20): laporan triwulan N hanya memuat anggaran
sampai triwulan N. Kolom triwulan setelahnya tetap ada namun bernilai
0 (anggaran belum dilaporkan), dan kolom "Jumlah" adalah penjumlahan
kolom yang tampil (kumulatif), bukan pagu tahunan penuh. Semua baris
program 1.1–1.8 tetap ditampilkan. Contoh: laporan TW II memuat TW I +
TW II; TW III/IV = 0.

Scope semester (2026-10-21): `format_k2` juga terdaftar pada scope
semester dan merender **dua kolom `Semester I` dan `Semester II`**
(pengganti kolom TW I–IV). Laporan Semester I hanya memuat Semester I,
sedangkan laporan Semester II bersifat kumulatif (Semester I + Semester
II) dengan kolom "Semester I" tetap menampilkan angka semester
pertama; kolom "Jumlah" adalah penjumlahan kolom yang tampil.
Pemetaan periode: Semester I = TW 1–2, Semester II = TW 3–4. Judul
identitas memakai `period_row_label` (`SEMESTER`/`TRIWULAN`) dan
`period_range` dari `k2MonthRangeFromMonths()`, mis. Semester II =
"01 Juli s.d 31 Desember <tahun>".

Scope bulanan (2026-10-24): `format_k2` juga terdaftar pada scope
bulanan. Kolom tetap TW I–IV dengan batas kumulatif triwulan yang memuat
bulan terpilih (kolom TW setelahnya 0); label periode memakai nama
bulan dan `period_range` adalah rentang bulan itu sendiri. Dikunci oleh
`FormatK2ReportTest::test_k2_monthly_*`.

Implementasi: `SpjPeriodicReportPrintService::k2Data/k2QuarterLabel/
k2SemesterLabel/k2MonthRange/k2MonthRangeFromMonths`, cabang `k2` di
`document.blade.php`, partial `report-k2-1.blade.php` (5 kolom semester /
7 kolom triwulan) dan `report-k2-2.blade.php`,
`SpjPeriodicReportExcelService::writeK2`, registrasi
`SpjPeriodicReportRegistry` scope bulanan + triwulan + semester.
Status visual/runtime: RVR sampai QA browser/PDF aktual dijalankan.

## SPTJM (2026-10-08)

Presentasi `sptjm_doc` (`sptjm`, semua scope): kop sekolah, judul
SURAT PERNYATAAN TANGGUNG JAWAB MUTLAK, identitas penanda tangan
(Kepsek; NIK isian manual), redaksi resmi (tanggung jawab penuh atas
penggunaan dana + nominal penerimaan/penggunaan periode dari mirror,
kesediaan ganti rugi kerugian negara, penyimpanan bukti untuk aparat
pengawas), tempat/tanggal, dan tanda tangan tunggal Kepsek +
"Materai 10.000". Status visual/runtime: RVR sampai QA browser/PDF
aktual dijalankan.

Implementasi: `SpjPeriodicReportPrintService::sptjmData`, cabang
`sptjm_doc` di `document.blade.php`,
`SpjPeriodicReportExcelService::writeSptjm`.

## Lebar kolom persentase (2026-10-20)

Seluruh tabel cetak di `periodic-reports/partials/**` tidak lagi memakai
lebar piksel/otomatis. Setiap tabel merender `<colgroup>` dari array
persentase per kolom melalui partial bersama
`periodic-reports/partials/reports/colgroup.blade.php`
(`@include(..., ['widths' => [...]])`). Gaya tabel memakai
`table-layout: fixed`, sementara aturan `width` piksel pada
`document-styles.blade.php` (`.meta-table td:first-child`,
`.bku-identity-block`, `.signature-table td`, `.bpk-table`) dihapus atau
diubah menjadi persentase.

Array lebar per format:

- BKU/Pembantu Kas 8 kolom, Pembantu Bank 9, Pajak 12,
  `transaction_recap` 9, `account_summary` 7, dan fallback bagi rata
  untuk presentasi lain (`report-ledger-1.blade.php`);
- Rekap BOSP 15 kolom (No, Standar Nasional Pendidikan, 12 sub program,
  Jumlah), ringkasan 9 kolom, meta identitas 2/4 kolom; sejak 2026-10-21
  lebar K7A dan BPK dibaca dari
  `config('spj.periodic_report_column_widths')` (K7A juga memakai
  `identity` dan `meta`, BPK memakai `meta`/`table`/`signature`), dengan
  fallback default di partial. Angka persentase aktif mengikuti isi
  konfigurasi tersebut, bukan konstanta view;
- RPD 7 kolom dasar + jumlah kolom bulan; sisa 28% dibagi rata ke kolom
  bulan (`report-rpd-2.blade.php`);
- A1 8 kolom, K-2 7 kolom triwulan / **5 kolom semester** (No, Uraian,
  Jumlah, Semester I, Semester II), K7 9 kolom, K7B 3 kolom, K7C 2 kolom,
  BPK 6 kolom, serta tabel identitas/tanda tangan 2–3 kolom.

`$rpdColspan` pada RPD ikut dikoreksi menjadi jumlah kolom sebenarnya
(`count($rpdBaseWidths) + count($rpdMonths)`), sehingga baris nomor
1..N dan baris "PROGRAM SEKOLAH" selaras dengan 10 kolom (7 + 3 bulan).
Tidak ada perubahan pada registry, perhitungan nilai, tenant boundary,
penomoran, atau lifecycle dokumen.

## Status verifikasi (2026-10-21)

Sinkronisasi dokumentasi registry terhadap source diverifikasi dengan:

```text
SpjPeriodicReportRegistryTest (Feature + Unit),
SpjPeriodicReportPrintableTest,
SpjPeriodicReportModuleUiTest                  : 13 passed / 103 assertions
SpjPeriodicReportRegistry::packages()          : 37 slot / 18 report key
```

Perubahan scope semester (K-2 dua kolom semester + RPD kolom triwulan)
diverifikasi dengan:

```text
FormatK2ReportTest        : 9 passed / 105 assertions
RpdBosReportTest          : 14 passed / 136 assertions
```

Regression gabungan 11 kelas (RpdBosReport, BkuOfficialLedger, BosA1Report,
FormatK2Report, K7bK7cReport, SpjPeriodicReportPrintable,
SpjPeriodicReportRegistry Feature + Unit, SpjPeriodicReportModuleUi,
SpjReportLayout, WebRouteSmoke): **80 passed / 776 assertions** (dijalankan ulang setelah perbaikan kolom RPD semester).

Aturan kolom Belanja Modal A-1 (2026-10-21, dikonfirmasi pengguna):
kode rekening `5.2` = BELANJA MODAL, `5.2.02` = BELANJA MODAL PERALATAN
DAN MESIN, `5.2.05` (dan `5.2` lainnya) = BELANJA MODAL ASET TETAP
LAINNYA. Teks jabatan penanda tangan A-1 juga dikonfirmasi memakai
"Bendahara / Pemegang Kas" (bukan "Pemegang Kas Sekolah"), sehingga
assertion `BosA1ReportTest` diselaraskan dengan source.

Perubahan lebar kolom persentase diverifikasi dengan:

```text
BkuOfficialLedgerTest, BpkDinasFormatTest, BosA1ReportTest,
FormatK2ReportTest, RpdBosReportTest, K7bK7cReportTest,
RekapBudgetRealizationTest, SpjPeriodicReportPrintableTest,
SpjPeriodicReportModuleUiTest                 : 48 passed / 485 assertions
php artisan view:clear + view:cache           : Blade templates cached
```

Kontrak **source/data** yang tercatat di dokumen ini tetap mengacu pada
regression per format (`BkuOfficialLedgerTest`, `BpkDinasFormatTest`,
`BosA1ReportTest`, `FormatK2ReportTest`, `RpdBosReportTest`,
`K7bK7cReportTest`, `RekapBudgetRealizationTest`,
`SpjPeriodicReportPrintableTest`). Tampilan cetak/PDF tetap **RVR** karena
belum dibuka di browser/PDF viewer aktual pada batch dokumentasi ini.
