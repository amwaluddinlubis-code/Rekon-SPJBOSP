# SPJ BOSP Web — Current Progress / Open Issues

## Integrasi SiPLah Toko Ladang — MVP cache + tautan overlay (2026-12-25)

- Ruang lingkup MVP yang disetujui: helper WebView2 lokal membuka halaman login resmi SiPLah dan hanya meneruskan cookie sesi yang diizinkan; server menyimpan cookie terenkripsi per pengguna; pengguna menarik salinan pesanan/detail/dokumen per sekolah untuk dibaca saat offline, lalu menautkan pesanan ke transaksi BKU/ARKAS yang sudah ada sebagai overlay SiPLah tanpa membuat baris sumber baru.
- Backend: tabel pusat `siplah_sessions`, `siplah_pairing_codes`, `siplah_orders`, `siplah_documents` (migrasi `2026_12_25_000001_create_siplah_integration_tables.php`), model dengan cookie `encrypted:array` + hidden, layanan `App\Services\Siplah\*` (cookie policy allowlist `api_siplah_session` + `XSRF-TOKEN`, API client tanpa redirect/retry 419, normalizer status/dokumen, pairing code hash sekali pakai, sync pull/upsert, cache dokumen privat dengan validasi MIME + magic bytes, overlay transaksi), serta controller `SiplahController` dan `SiplahHelperController`.
- Keamanan/otorisasi: route baca (`siplah.index`, `siplah.show`, `siplah.documents.show`) berada dalam `auth + active-school + active-year + spj-active-context`; route tulis (`connect`, `disconnect`, `pull`, `refresh`, `link`) ditambah `operator-or-administrator`; endpoint helper `POST /siplah/helper/session` di luar auth, dikecualikan CSRF, throttle 10/menit, dan diautentikasi pairing code sekali pakai. Cookie sesi tidak pernah dikembalikan ke browser/view/JSON.
- UI: halaman `resources/views/siplah/index.blade.php` dan `show.blade.php` (status sesi, tarik pesanan, rincian barang, katalog dokumen, tombol **Unduh Paket PDF**, form tautan transaksi), menu sidebar "Integrasi SiPLah" di grup Data & Integrasi, serta breadcrumb.
- Helper: `bridge/src/ARKASBridge` kini juga menargetkan `net10.0-windows` dengan WebView2 (`Microsoft.Web.WebView2` 1.0.4443.33); perintah `ARKASBridge.exe --command siplah-login --server "<url>" --code "<kode>"` membuka `https://siplah.tokoladang.co.id/login`, memantau cookie allowlist, dan mengirim JSON ke server. Target `net10.0` lama tetap ada untuk pembacaan database lintas platform; command `siplah-login` pada build non-Windows mengembalikan error jelas.
- Pairing terbalik (2026-12-25 malam, atas laporan uji coba nyata kode pairing kedaluwarsa): jalan utama kini helper dijalankan tanpa `--code` (`ARKASBridge.exe --command siplah-login --server "<url>"`), login di jendela resmi, lalu helper menampilkan kode pendek 8 karakter (`XXXX-XXXX`, alfabet tanpa I/L/O/0/1) yang dimasukkan pengguna di halaman Integrasi SiPLah (`POST /siplah/klaim`, operator/administrator, throttle 10/menit) untuk mengklaim sesi. Server menitipkan sesi terverifikasi sebagai `siplah_pending_sessions` (migrasi `2026_12_25_000002`, cookie terenkripsi + hidden, hash kode + hash claim token, TTL `pending_ttl_minutes` default 10 menit sejak kode tampil); helper mempolling `POST /siplah/helper/pending/status` dengan claim token dan menutup jendela sesudah klaim. Klaim menghapus cookie pending dan mengikat sesi ke pengguna yang sedang login di aplikasi; kode salah/kedaluwarsa/sudah diklaim ditolak generik. Cara lama berkode dari aplikasi (`siplah.connect` + `--code`) tetap tersedia sebagai cadangan. Evidence: 2 tes baru `test_reverse_pairing_*` PASS (pending terenkripsi tanpa bocor cookie/email, status pending→claimed, kode salah tidak mengklaim, klaim huruf kecil tanpa tanda hubung, klaim kedua ditolak, cookie belum login 409 tanpa baris pending, kode kedaluwarsa ditolak). RVR: helper Windows hasil rebuild + login SiPLah nyata dengan alur terbalik belum terverifikasi di PC.
- Paket PDF dokumen SiPLah: `GET /siplah/{orderId}/paket-pdf` (`siplah.documents.bundle`, throttle 30/menit) menggabungkan Kuitansi, Invoice, BAST, Gambar BAST, Surat Hasil Pemeriksaan, lalu Surat Pesanan menjadi satu PDF (urutan tetap) memakai `SiplahPdfBundleService` + `setasign/fpdi` 2.6.12 + `setasign/fpdf` 1.9.0. Dokumen diambil dari cache privat lebih dulu; yang belum tersimpan diambil dari SiPLah bila sesi pengguna masih terhubung. Bila hanya sebagian tersedia, PDF tetap dibuat dan dokumen yang dilewati dilaporkan lewat flash warning; batas total sumber 50 MB. Tidak ada cookie/sesi yang diekspos.
- Pelengkapan nama penyedia dari detail (2026-12-26, dari uji nyata SDN 316: respons daftar SiPLah tidak memuat merchant, nama penyedia hanya ada di detail pesanan sehingga 7 dari 10 pesanan tampil "-"): setiap Tarik Pesanan kini otomatis melengkapi pesanan yang `merchant_name`-nya kosong lewat `refreshDetail()`, dibatasi `spj.siplah.detail_fill_limit` (env `SPJ_SIPLAH_DETAIL_FILL_LIMIT`, default 50 per penarikan); satu detail gagal tidak menggagalkan penarikan daftar, sesi kedaluwarsa menghentikan pelengkapan sisanya, dan pesan hasil tarik menyebut jumlah yang dilengkapi dan yang belum. Tes lama pairing yang flaky (cookie tanpa XSRF memicu panggilan `/public/csrf-cookie` yang tidak dipalsukan sehingga hasil tergantung jaringan nyata, 502 vs 409) diperbaiki dengan memalsukan endpoint CSRF itu + `Http::preventStrayRequests()`. Evidence: `php artisan test --compact tests/Feature/SiplahIntegrationTest.php` → 18 tes, 253 assertion, PASS; pint bersih; `git diff --check` bersih. Di PC sesudah pull: klik Tarik Pesanan sekali lagi dengan filter yang sama.
- Hapus data tarikan SiPLah (2026-12-26, permintaan AMWAL): panel danger-zone "Hapus Semua Data Tarikan" di `/siplah` (`POST /siplah/hapus-data`) menghapus salinan lokal pesanan + dokumen ter-cache (baris dan berkas) sekolah aktif; tombol Hapus per baris (`POST /siplah/{orderId}/hapus`) untuk satu pesanan. Pesanan yang sudah tertaut ke transaksi SPJ dipertahankan/ditolak agar overlay tidak kehilangan sumber; koneksi akun tidak diputuskan; data di SiPLah tidak terpengaruh dan dapat ditarik lagi. Keduanya operator/administrator + konfirmasi. Evidence: tes baru `test_destroy_pulled_data_*` (berkas cache ikut terhapus, tertaut & sekolah lain utuh, hapus per pesanan tertaut ditolak); suite integrasi 20 tes hijau.
- Perbaikan header upstream SiPLah & retry helper (2026-12-26): `SiplahApiClient` kini mengirim `Origin: https://siplah.tokoladang.co.id` dan `Referer: https://siplah.tokoladang.co.id/` pada setiap request; tanpa keduanya API pembeli mengabaikan cookie sesi valid dan membalas 401 sehingga endpoint helper mengembalikan 409 `not_authenticated`. Helper `SiplahLoginForm` hanya mengirim ulang pending/session saat signature cookie allowlist berubah atau jeda 8 detik lewat (20 detik saat 429 + `Retry-After`), sehingga tidak menghabiskan throttle 10/menit; timeout HTTP helper 60 detik. Evidence: PHPUnit gabungan 4 suite SiPLah 42 tes, 429 assertion, PASS; publish `win-x64` sukses; uji live: helper dengan sesi WebView2 aktif menampilkan kode pending, klaim pengguna id=1 mengubah `siplah_sessions` menjadi `CONNECTED`, lalu panggilan nyata via sesi tersimpan berhasil untuk `GET /buyer/profile`, `GET /buyer/orders` (10 pesanan), `GET /buyer/orders/{id}/details`, serta unduhan PDF PO (85.823 byte) dan kuitansi (82.137 byte) dengan magic `%PDF`. RVR: penggabungan paket PDF dari unduhan nyata via endpoint aplikasi dan QA browser belum diuji ulang.
- Evidence lokal: `vendor/bin/phpunit tests/Feature/SiplahIntegrationTest.php` → 15 tes, 204 assertion, PASS (pairing/expiry/enkripsi, endpoint helper, gate peran, pull + paginasi + header cookie/XSRF, refresh XSRF, sesi kedaluwarsa 401, refresh detail, halaman render tanpa bocor cookie, cache dokumen PDF + MIME/magic-byte + offline + allowlist, isolasi sekolah, tautan overlay + penolakan non-BARANG/konteks lain). `php -l` bersih untuk seluruh file PHP baru/berubah; `php artisan view:cache` sukses; `php artisan route:list --path=siplah` memuat 10 route; `dotnet build` target `net10.0` dan `net10.0-windows` sukses dan publish win-x64 dijalankan.
- Evidence paket PDF: `vendor/bin/phpunit tests/Feature/SiplahPdfBundleTest.php` → 7 tes, 65 assertion, PASS (urutan 6 dokumen, penggabungan PDF nyata via FPDI, auto-fetch dokumen yang belum tersimpan dengan sesi terhubung, subset offline + flash warning, error saat tidak ada dokumen, skip PDF rusak/non-PDF, isolasi sekolah + middleware, tombol di halaman rincian). Regresi gabungan SiPLah (`SiplahPdfBundleTest`, `SiplahIntegrationTest`, `SiplahPurchaseMvpTest`, `SiplahMarketplaceDocumentPolicyTest`) → 39 tes, 376 assertion, PASS. Uji teknis terpisah: FPDI berhasil menggabungkan 6 PDF nyata dari cache SmartSPJ satu pesanan (8 halaman).
- RVR / belum terverifikasi: penggabungan paket PDF dari unduhan nyata via endpoint aplikasi, tampilan browser nyata, dan QA alur UI penuh. (Login akun SiPLah nyata via WebView2, kode pending + klaim, panggilan API nyata `/buyer/profile`, `/buyer/orders`, `/buyer/orders/{id}/details`, serta unduhan dokumen PO/kuitansi sudah diverifikasi live pada 2026-12-26.) Semua data upstream pada tes berasal dari `Http::fake()`/fixture PDF lokal. Belum ada commit/push.

## Bilah filter Persiapan satu baris (2026-12-12)

- Laporan operator: bilah filter tab Persiapan menjadi dua
  baris karena segment Periode dan dropdown nilainya
  bertumpuk. Di desktop (>=1024px) bilah kini benar-benar
  satu baris: segment dan dropdown berdampingan, dropdown
  periode tetap 8rem, lebar diambil dari kolom
  Cari/Status/Kategori yang dipangkas. Mode Semua tanpa
  dropdown: kolom periode menyusut dan Cari melebar, tinggi
  bilah tidak berubah. Layar sempit tetap membungkus wajar.
  Ujicoba harness empat mode (Bulan/Triwulan/Semester/Semua)
  terang+dark: semua kontrol sebaris, tinggi bilah 105px.
  Logika filter dan nama parameter tidak berubah.

## Tombol ganda halaman Paket SPJ dihapus (2026-12-11)

- Laporan operator: baris "Semua paket / Lihat Transaksi"
  tampil ganda bertumpuk di halaman Paket SPJ. Baris atas
  (Semua paket ke tab Persiapan) di spj/index.blade.php
  dihapus; tersisa satu baris navigasi paket: Semua Paket
  ke tab Paket + Lihat Transaksi ke detail transaksi, berlaku
  untuk semua tab paket. Tombol header Pusat Dokumen tidak
  diubah.

## Koreksi compact: hanya tabel Rincian Transaksi (2026-12-11)

- Operator mengoreksi: compact hanya tabel rincian transaksi,
  bukan semua panel. Jarak antar-panel, hero, statistik, panel
  referensi, kartu Status Paket SPJ, dan tombol di luar tabel
  dikembalikan seperti sebelum 3b2aac1 agar sama dengan halaman
  lain; kekompakan tabel rincian dipertahankan penuh.

## Rincian Transaksi paling compact (2026-12-11)

- Atas penilaian operator hasil audit sebelumnya kurang ringkas,
  halaman Rincian Transaksi dibuat paling compact: jarak antar
  panel gap-3, hero/statistik/panel referensi/status paket rapat,
  tabel rincian padding baris py-0.5 font 13px tabular, textarea
  uraian 1 baris 32px (title penuh, membesar 3 baris saat fokus),
  baris sumber ARKAS 11px terpotong elipsis ber-title, kolom
  uraian min 320px dan rekening 132px, tombol ringkas. Harness
  13 baris: tinggi tabel 1215px menjadi 830px, baris 89px
  menjadi 60px. Logika/nama field form tidak berubah.

## Audit GUI Rincian Transaksi 15 + Rincian Paket 18 temuan (2026-12-11)

- Rincian Transaksi: uraian item jadi textarea membungkus (tidak
  terpotong), tombol utama solid beda badge, teks kecil kontras
  naik, tombol Salin berlabel, tombol melayang diperkecil di
  halaman ini, kolom No/Rekening dirampingkan dan uraian
  dilebarkan, menu aktif sidebar dark diperkuat, ikon statistik
  seragam, logo hero mati, referensi sejajar tanpa titik akhir
  kode, kartu status paket grid, zebra tabel jelas, Satuan rata
  tengah. Sidebar celah/logo global dan radius global tidak
  diubah (di luar halaman).
- Rincian Paket: tabel berkepala kolom No/Nama/Volume/Satuan/
  Harga/Rek/Jumlah sekali di atas, angka rata kanan, baris
  Total; uraian ber-title, kode kegiatan badge tanpa titik
  akhir, metadata ber-Rp dan label kontras, panel SiPLah
  auto-fit, wadah tab selebar isi, Validasi jadi kartu, label
  tombol paket dibedakan (Pratinjau/Excel/PDF Paket), grid
  dokumen satu kolom bila satu template, kapitalisasi Lihat
  Transaksi disamakan.
- Verifikasi: compile Blade bersih (nol direktif tak
  terkompilasi), harness kaskade CSS terang+dark tombol utama
  solid dan textarea radius 16px.

## Perbaikan ParseError halaman Checklist (2026-12-11)

- Laporan operator: halaman checklist error ParseError
  unexpected endforeach di checklist.blade.php:78 sesudah
  rangkaian audit. Akar sebenarnya: @php(...) sebaris berisi
  match berkurung kurawal membuat Blade berhenti mengompilasi
  sisa berkas. Dua @php status paket diubah jadi blok
  @php/@endphp dan sintaks PHP alternatif mentah diganti
  direktif Blade; @php sebaris $rowState berkurung bersarang
  juga diubah jadi blok. Hasil compile terverifikasi nol
  direktif tak terkompilasi, php -l bersih, tes checklist hijau.

## Audit GUI Checklist paket: 15 temuan dikerjakan (2026-12-11)

- Status paket berlabel jelas berwarna sesuai keadaan, hint
  kartu statistik tidak campur penyebut, Cocokkan BKU-Kwitansi
  tiga keadaan (cocok/netral/tidak cocok) dengan kolom sejajar,
  label border berlatar solid, grup daftar lengkap sejajar
  kolom, badge pasif kotak kecil kontras, logo hero dimatikan,
  Buka paket tombol utama, breadcrumb ringkas, baris checklist
  lebih pendek, penamaan SiPLah/SPJ disamakan, riwayat
  bertanggal terbaca, textarea catatan pendek, ruang aman
  tombol kembali-ke-atas.

## Tombol Batalkan Siap READY ke DRAFT (2026-12-11)

- Permintaan operator: cara mengubah status READY ke DRAFT.
  Panel Validasi Sebelum Cetak kini menampilkan tombol
  "Batalkan Siap" pada paket READY (rute spj.unready);
  status kembali DRAFT, ready_at dikosongkan, tercatat audit.

## Meta rincian paket sejajar 4 kolom (2026-12-11)

- Permintaan operator: Volume, Satuan, Harga, Rek pada baris
  Rincian Paket dibuat sejajar. Keempatnya kini kolom tetap
  berlebar sama di semua baris item.

## Tulisan rekomendasi penyedia dihilangkan (2026-12-11)

- Permintaan operator: tulisan "Rekomendasi dari BNU… — boleh
  diubah" dihilangkan. Isi otomatis pemilik/penerima dari
  transaksi penyedia yang sama tetap jalan, tanpa teks petunjuk.

## Work Order: uraian 1 baris, tanggal 4 grid (2026-12-11)

- Permintaan operator: Uraian pekerjaan 1 baris (sebaris Lokasi
  pekerjaan, grid 4 kolom), lalu Tanggal RAB, Tanggal SPK,
  Tanggal mulai, Tanggal selesai berurutan dalam 1 baris 4 grid.

## Margin bawah label border nol (2026-12-11)

- Permintaan operator: margin-bottom label dijadikan 0, pada
  aturan label x-ui.field dan aturan umum
  form label:not(.inline-flex):not(.flex), termasuk semua pola
  label polos (select Daisy dan field tanggal).

## Audit GUI Isian Manual semua kategori: 11 temuan dikerjakan (2026-12-11)

- (1) Label Bahan/Upah tautan Pemeliharaan kini duduk di border
  select seperti label lain. (2) Select Salin dari paket jasa
  native berlebar tetap, tidak terpotong. (3) Kontras dark panel
  Acara diverifikasi harness kaskade asli: terbaca, tanpa
  pucat-di-atas-pucat; verifikasi visual di PC tetap RVR.
  (4) Tab rel pil terkonfirmasi benar di kode/harness (temuan
  basi, PC belum build saat audit). (5) Textarea Uraian
  pembayaran dipendekkan. (6) Placeholder NPWP berupa contoh
  format, kontras placeholder dinaikkan, teks Belum diterbitkan
  dan tombol Prev/Next nonaktif lebih terbaca. (7) Border kotak
  radio SiPLah netral, Status invoice tampil kapital.
  (8) Kartu kategori seimbang 2:2 mengurangi ruang mati, select
  Salin Acara berlabel border, tombol Salin nonaktif lebih
  terbaca, Jumlah Peserta rata kiri. (9) Textarea Uraian
  pekerjaan dipendekkan, grid Work Order 3 kolom, kotak
  peringatan peserta dilunakkan. (10/11) Tabel editor baris
  (SPPD/Honor) berlebar minimum dan menggulir dalam kotaknya;
  baris Total Pemeliharaan disembunyikan saat tabel kosong.

## Toolbar Susun cepat panel Acara dirapikan (2026-12-11)

- Laporan operator: tampilan panel Acara hancur. Terkonfirmasi
  pada baris Susun cepat: select Salin dari paket tertekan jadi
  pil sempit tak terbaca dan tombol Simpan urutan membungkus dua
  baris. Grid 16 kolom diganti flex wrap, tombol tidak membungkus
  teks, select salin berlebar tetap dan native.

## Kategori SPPD tidak lagi melebarkan form (2026-12-11)

- Laporan operator terkonfirmasi: mengubah kategori ke SPPD
  melebarkan seluruh grid kanan Data Umum dan memotong kolom
  kanan (termasuk NIP PJ) keluar layar; lima kategori lain
  normal. Akar: tabel Pelaksana SPPD yang lebar mendorong lebar
  minimum fieldset/form. Form, wadah, fieldset kunci, dan panel
  Data Umum kini min-w-0 sehingga tabel menggulir di dalam
  kotaknya sendiri.

## Lebar PJ dan NIP PJ disamakan (2026-12-11)

- Permintaan operator: Penanggung Jawab Kegiatan dan NIP PJ sama
  lebar. Kolom NIP PJ yang semula tetap 14rem (sm:w-56) kini
  flex-1 sama dengan kolom nama PJ di Isian Manual paket.
  Keterangan di bawahnya dihilangkan.

## Label field tanggal naik 2px lagi (2026-12-11)

- Permintaan operator: khusus type date label dinaikkan lagi 2px
  dari label lain (total 4px di atas posisi awal); terverifikasi
  harness jarak label tanggal 13px vs label lain 11px.

## Label geser kiri 3px, latar solid lagi (2026-12-11)

- Permintaan operator: label digeser ke kiri 3px dan jangan
  dibuat transparan. Kelima pola label kini left calc(.8rem - 3px)
  dengan latar solid sewarna permukaan dan tanpa halo teks.

## Label border naik 2px (2026-12-11)

- Permintaan operator: label di border dinaikkan 2px. Kelima pola
  label (x-ui.field, label polos dua pola, field tanggal, select
  Daisy) digeser dari top -.05rem ke calc(-.05rem - 2px);
  terverifikasi harness jarak label ke tepi input 9px → 11px.

## Label select Daisy ikut di border (2026-12-11)

- Temuan pemeriksaan halaman Isian Manual paket 83: tinggi input
  teks/select/tanggal sudah sama (terukur 35px semua), tetapi label
  Kategori SPJ dan Metode pembayaran masih di atas input karena
  select biasa dibungkus div.ui-daisy-select oleh JS sehingga pola
  label polos tidak mengenalinya. Pola label diperluas ke bungkus
  Daisy; halo teks label diperkuat agar garis border tidak
  terlihat mencoret label transparan.

## Tinggi input kembali seperti semula (2026-12-11)

- Koreksi operator: field input terlalu tinggi. Kenaikan tinggi
  kontrol berlabel-border (2.75rem + padding atas) dicabut untuk
  semua pola label termasuk field tanggal; ukuran input kembali
  seperti semula, label tetap duduk di border dengan latar
  transparan.

## Latar label border transparan (2026-12-11)

- Saran operator: background label dibuat transparan saja, agar
  tidak terlihat seperti tempelan di panel berwarna apa pun.
  Latar label semua pola (x-ui.field, label polos, legenda grup)
  kini transparan dengan halo teks tipis sewarna permukaan agar
  garis border tidak menembus huruf label.

## Field tanggal tidak tertutup label lagi (2026-12-11)

- Koreksi operator: field tanggal tertutup label. Akar: input
  tanggal tampil dibungkus span oleh indonesian-date-input.js,
  sehingga aturan tinggi/padding kontrol berlabel-border tidak
  menjangkau input tampilnya dan nilai tanggal tertimpa label.
- Perbaikan: aturan kontrol menjangkau input di dalam bungkus
  tanggal untuk ketiga pola label; latar label otomatis mengikuti
  panel surface-soft/surface-muted agar tidak seperti tempelan
  putih (kasus panel Dokumen Pengadaan).

## Label di border: dirapikan + label polos ikut (2026-12-11)

- Koreksi operator dari halaman Penomoran/Isian Manual paket:
  label terlalu rendah menimpa nilai/placeholder, tombol ? oval
  tinggi, legenda grup berbentuk pil abu, dan label Isian Manual
  belum di border karena memakai label polos di luar `x-ui.field`.
- Perbaikan: kontrol berlabel-border lebih tinggi (2.75rem) dengan
  teks duduk di bawah garis label; tombol ? dipaksa bulat 1rem;
  legenda fieldset disamakan dengan label field; label polos dua
  pola (div>label+kontrol dan label>span+kontrol, dipakai form
  Isian Manual/editor penerima/filter) mendapat perilaku border
  yang sama lewat CSS global; latar label panel Data Umum
  disesuaikan warna panelnya.

## Label input duduk di border input (2026-12-11)

- Perintah operator: tempatkan semua label input di border input
  masing-masing. Semua label field melewati komponen `x-ui.field`
  (417 pemakaian): label kini menimpa garis border atas kontrol
  (notched outline), termasuk tombol ? petunjuk di sebelahnya,
  dengan latar label sewarna permukaan panel.
- Berlaku untuk field berisi input teks/select/textarea; field
  checkbox/radio/file tetap label di atas seperti biasa. Label
  polos di luar komponen adalah label checkbox/filter sebaris,
  bukan label field, jadi tidak diubah.
- Verifikasi harness kaskade asli: label input/select/textarea
  berposisi absolut menimpa border, checkbox tetap statis.

## Petunjuk bantuan jadi tombol ? + modal (2026-12-11)

- Perintah operator: setiap petunjuk bantuan diganti tombol ? yang
  bila diklik menampilkan modal berisi petunjuk tersebut.
- Semua petunjuk field memakai prop `hint` komponen `x-ui.field`
  (133 pemakaian di 40 berkas): teks petunjuk di bawah field dicabut,
  diganti tombol ? di samping label. Klik membuka modal petunjuk
  global baru `x-ui.hint-dialog` (judul = label field, isi =
  petunjuk; tutup via tombol Mengerti, klik latar, atau Escape),
  terpasang di layout utama dan layout publik (setup, pilih tahun).
- Verifikasi render Blade: tombol ? + data petunjuk tampil, teks
  petunjuk lama hilang, modal ter-render.

## Semua komponen tab seragam rel pil (2026-12-11)

- Perintah operator: cari semua elemen yang memakai komponen tab dan
  buat perilakunya sama. Pemakai terinventarisasi: `x-tabs` (tab
  utama SPJ, Data ARKAS), tab paket SPJ, Laporan Audit, Database
  Manager, Direktori Referensi, dan tab Jenis SK pegawai.
- Perilaku rel pil tersegmentasi dipindah dari cakupan SPJ ke aturan
  global `.ui-tabs`/`.ui-tabs-list`/`.ui-tab` di
  `ui-generalization.css`: wadah membulat selebar isi, tab 2.5rem
  radius penuh, aktif terisi penuh warna aksi (dark teal terang),
  tanpa garis bawah. Aturan tab lama terlingkup SPJ dan pengecualian
  tema Apple dicabut; lencana hitungan tab database menyesuaikan.
- Verifikasi harness kaskade asli tanpa cakupan SPJ: tab aktif
  bg rgb(20,184,166), radius 999px, tinggi 40px.

## Tab Pusat Dokumen SPJ jadi rel pil tersegmentasi (2026-12-11)

- Keluhan operator sesudah audit: tampilan tab masih jelek, terutama
  tab aktif. Akar: radius pil kalah dari aturan generik
  `.ui-tab { border-radius: 0 !important }` sehingga tab aktif jadi
  kotak mint bersudut siku + garis bawah tidak sejajar, dan tab paket
  aktif nyaris tanpa penanda.
- Perbaikan: tab utama dan tab paket memakai rel pil yang sama
  (wadah surface-soft berborder radius penuh selebar isi), tab
  setinggi 2.5rem radius penuh, aktif terisi penuh warna aksi,
  garis bawah dicabut, ikon lebih kecil. Di dark aktif teal terang.
- Verifikasi harness kaskade asli: tab aktif kedua baris
  bg rgb(20,184,166), radius 999px, tinggi 40px.

## Audit GUI Pusat Dokumen SPJ: 13 temuan diperbaiki (2026-12-11)

- **Pemicu**: audit GUI semua tab Pusat Dokumen SPJ (Persiapan, Paket,
  Atribut SPJ, Laporan, Monitoring, tab paket Rincian/Isian Manual/
  Rincian Pajak/Penomoran) + uji Dark Professional; operator memilih
  kerjakan semuanya.
- **Perubahan per temuan**:
  1. Grid filter daftar dirampingkan (track Periode 26rem → 16,5rem,
     Status/Kategori 7rem → 9rem, Cari 10rem → 12rem) di bar filter
     bersama + Persiapan; placeholder dipendekkan; root `x-ui.field`
     kini `ui-field min-w-0`.
  2. Logo hero dimatikan di /spj; nilai strip statistik seragam warna
     teks kuat (ikon semantik); tab utama & tab paket selebar label
     dengan latar pil saat aktif.
  3. Persiapan: chip `lg:3/xl:5` radius kartu, tombol Rekap Triwulan
     di samping judul, pill status semantik naik ke latar -100/border
     -300 + `nowrap` (semua status), kategori kosong tampil
     "Belum dikategorikan", uraian `line-clamp-2` + title.
  4. Paket: colgroup + `min-w-[68rem]`, uraian `line-clamp-2` + title,
     nilai `nowrap`, nomor dokumen `break-all`.
  5. Atribut: tabel `table-fixed` colgroup persen + `min-w-[72rem]`,
     kolom Aksi ikut sticky, detail atribut lebih ringkas
     (`spj-attribute-detail`), nomor mono `break-all`.
  6. Laporan: kartu ringkasan label di atas nilai `nowrap tabular-nums`
     (nominal tidak lagi pecah di tengah angka); Pratinjau Massal
     pindah ke ujung baris filter kedua.
  7. Monitoring: pengulangan teks dihapus (legenda status sekali),
     kartu status periode dan form admin lebih ringkas, label badge
     pendek (Draft/Dibatalkan/Belum disiapkan).
  8. Kotak Nomor Dokumen SPJ `shrink-0 lg:min-w-56`, kolom kiri
     `min-w-0 flex-1`, placeholder "Belum ditetapkan" `nowrap` non-mono.
  9. **Bug data**: pill total Rincian menjumlahkan `items->sum('amount')`
     kolom lokal warisan (selalu Rp 0) → kini jumlah
     `sourceValue('amount')` mirror, sama dengan barisnya. Tombol
     Dokumen Paket berlabel teks terlihat (Pratinjau/Excel/PDF) +
     penanda "Seluruh paket:".
  10. Isian Manual: grid Data Umum 2fr:3fr, textarea mengisi tinggi,
      label Penerima/Pemilik dipendekkan, label NIP PJ di atas input
      sejajar nama PJ, placeholder pendek, petunjuk kuning/biru
      diganti sesuai tampilan sebenarnya, bilah aksi flex
      (Prev kiri, Simpan tengah, Next kanan).
  11. Rincian Pajak: komponen sebagai daftar label–nilai ringkas
      (nol diredupkan), Total Pajak & Nilai Dibayarkan baris
      kesimpulan menonjol.
  12. **Bug data**: Tanggal Sumber membaca atribut lokal
      `transaction_date` (kosong) → `sourceCarbon()` mirror + fallback
      "—". Panel Belum bernomor menampilkan status validasi.
  13. Dark terlingkup SPJ (pola Dashboard): tombol primary teal
      `#2dd4bf`, border `--ui-line-strong`, teks muted `#aeb9c8`,
      tab aktif pil teal, panel kategori netral (tidak lagi cokelat
      gelap teks kuning). Segment periode aktif isian aksen.
- **Verifikasi**: harness kaskade `app.css` asli dark+terang (tab
  aktif pil teal, tombol Simpan teal, panel kategori netral);
  GuiAudit 23/23, SpjMainTabsRendering 9/9, SpjPreparationFilter 4/4,
  SpjTabFiltersLivewire 7/7, SpjReportLayout 15/15 (2 asersi sumber
  basi diluruskan), SpjPackagePeriodFilter 6/6,
  SpjPackageNavigationButtons 3/3.

## Badge Belum Dikerjakan sejajar kartu Lanjutkan Pekerjaan (2026-12-11)

- Atas saran operator: badge "Belum Dikerjakan" pada panel Transaksi
  Berikutnya dipindah ke kanan atas (sejajar badge status pada kartu
  Lanjutkan Pekerjaan), tidak lagi baris tersendiri di bawah meta,
  agar tinggi kedua kartu sama. Tinggi kartu disamakan penuh: grid
  kembali stretch (bukan `items-start`), kartu dan kartu dalamnya
  `h-full` flex, tautan aksi menempel di bawah (`mt-auto`), keadaan
  kosong terpusat mengisi ruang.

## Audit GUI Dashboard: 16 temuan diperbaiki (2026-12-11)

- **Pemicu**: operator meminta pemeriksaan Dashboard untuk peningkatan
  UI, termasuk uji coba tema dark (Light Modern + Dark Professional;
  tema dikembalikan sesudah uji).
- **Perubahan**:
  1. Keluarga oranye (`bg-orange-50/100`, border, teks) ikut
     digelapkan/diterangkan di `full-dark.css` — kotak Kondisi Sistem
     tidak lagi krem dengan teks pucat di dark.
  2. Progress bar progres keseluruhan tetap teal di dark beraksen
     netral; relnya lebih jelas.
  3. Banner prioritas di dark gradasi teal gelap berbingkai aksen;
     tombol utamanya teal terang, tidak lagi pucat seperti nonaktif.
  4. Tombol Semua Transaksi di hero berlatar permukaan + batas aksen.
  5. Menu aktif sidebar di dark berlatar aksen + garis tepi, ikon putih.
  6. Batas kartu dashboard di dark lebih kuat; ubin Kesegaran data
     ARKAS berborder dan tetap berbentuk ubin.
  7. Rel kanan sticky mengikuti guliran (ruang mati kanan bawah hilang).
  8. Baris antrean ringkas: langkah berikut menyatu di baris meta;
     pill Belum Dikerjakan amber jelas di kedua tema.
  9. Pengulangan angka dikurangi: kartu ringkasan keempat menjadi
     Selesai (dokumen final), mini-stat progres yang mengulang
     kartu ringkasan dihapus.
  10. Uraian kartu Lanjutkan/Transaksi Berikutnya memakai
      `sourceValue('description')` seperti antrean (tidak lagi
      "Uraian belum tersedia" padahal namanya ada).
  11. Kartu kerja tidak dipaksa sama tinggi (`items-start`).
  12. Nilai statistik seragam warna teks kuat; ikon tetap semantik.
  13. Prioritas Penomoran angka+deskripsi sejajar; pill sinkron
      sejajar judul Kondisi Sistem; label ubin satu baris;
      Detail sinkronisasi tombol berbatas.
  14. Radius/batas kartu dashboard diseragamkan token profil.
  15. Kode nomor bukti tetap teal di dark; tombol Kerjakan pil aksen.
  16. Logo hero dimatikan di Dashboard (sudah ada di sidebar).
- **Verifikasi**: harness kaskade `app.css` asli (dark) — kotak
  Kondisi Sistem gelap berteks terang, progress teal, tombol utama
  teal, kode BNU teal; tes GUI + dashboard hijau.

## Audit GUI halaman Transaksi: 12 temuan diperbaiki (2026-12-11)

- **Pemicu**: operator meminta analisis GUI halaman Transaksi lalu
  memerintahkan semua temuan dikerjakan (inspeksi visual tab PC +
  telaah kode; daftar temuan tersimpan di catatan goal).
- **Perubahan**:
  1. Breadcrumb global tidak lagi sticky — bar terpaku menimpa konten
     saat digulir dan memakan ruang vertikal permanen (semua halaman).
  2. Kolom ID/Status diperlebar 8.25rem → 13rem; pill status
     `nowrap` satu baris; nomor bukti + tanggal + SiPLah tampil utuh.
  3. Jarak baris uraian dirapatkan (`mt-1` → `mt-0.5`).
  4. Kontras dark: `--ui-muted` #9ca3af → #aeb8c6; teks semantik
     nada 600/700 (amber/emerald/rose/blue/indigo) ikut diterangkan
     di `full-dark.css` (sebelumnya hanya 800/900).
  5. Kartu tabel, kartu mobile, dan keadaan kosong beradius .75rem.
  6. Tombol Aksi menjadi pil (999px) dengan ikon titik-tiga baru
     (`more`), menggantikan glif ⋯; berlaku juga di Ruang Kerja SPJ.
  7. Paginasi: panah ← Sebelumnya / Berikutnya → di kedua tampilan
     vendor; ujung grup paginasi pil penuh.
  8. Segment Periode: keadaan aktif isian aksen penuh (tanpa garis
     bawah tab), lebar segmen sama (`flex-1`).
  9. Tombol Reset Filter pindah ke header panel filter (kanan judul).
  10. Ikon antrean mirip hamburger di samping pilihan baris diganti
      label teks "Baris".
  11. Nilai statistik Pajak/Dibayarkan diseragamkan ke warna teks
      kuat (ikon tetap semantik).
  12. Baris Pajak lebih ringan (`font-medium`) di bawah Total.
- **Verifikasi**: harness kaskade `app.css` asli (dark) — breadcrumb
  statis, badge nowrap, referensi tidak terpotong, Pajak
  rgb(252,211,77), radius tombol Aksi & paginasi 999px.

## Panel Filter Transaksi kini beradius penuh (2026-12-11)

- **Permintaan operator**: tambahkan border radius pada panel
  filter transaksi.
- **Sebab sudut atas kotak**: aturan khusus halaman transaksi di
  `transaction-list-actions.css` memaksa radius panel filter
  `0 0 .75rem .75rem` (hanya sudut bawah), warisan tata letak lama
  saat ringkasan statistik masih di dalam panel. Kini panel berdiri
  sendiri di bawah header, jadi sudut atasnya terlihat kotak.
- **Perubahan**: radius panel filter menjadi `.75rem` di keempat
  sudut. Panel filter halaman lain tidak berubah (sudah memakai
  `--profile-card-radius`).
- **Verifikasi**: harness kaskade `app.css` asli — radius terhitung
  12px di keempat sudut pada penampilan dark.

## Tombol navigasi garis tiga + tombol sticky footer diperbarui (2026-12-11)

- **Permintaan operator**: tombol navigasi diganti tombol toggle
  garis tiga, dan tombol sticky di footer diganti tombol yang bagus.
- **Perubahan**: tombol toggle sidebar di topbar kini selalu ikon
  garis tiga (`menu`) di semua ukuran layar — sebelumnya layar
  lebar menampilkan glif teks `»`/`«` dan garis tiga hanya di layar
  kecil; label aksesibilitas Perluas/Ciutkan sidebar tidak berubah.
  Tombol sticky kembali-ke-atas di pojok kanan bawah kini ikon SVG
  panah ke atas (sebelumnya glif teks `↑`) dengan ring, bayangan,
  dan cincin fokus; posisinya turun ke `bottom-5` karena tombol
  asisten yang dulu ditumpuk di bawahnya sudah tidak ada. Perilaku
  muncul sesudah gulir 320px dan gulir halus ke atas tidak berubah.
- **Verifikasi**: harness kaskade `app.css` asli pada penampilan
  dark — kedua tombol terbaca jelas; tes GUI audit hijau.

## Pill status semantik terbaca lagi di tema dark (2026-12-11)

- **Keluhan operator**: di tema Dark Professional, pill status
  "Sukses" pada tab Laporan (`/spj?tab=laporan`) hampir tidak
  terbaca; pemeriksaan halaman paket menemukan kelas yang sama pada
  pill "Belum" di tab Penomoran.
- **Akar masalah**: aturan dark semantik hanya menggelapkan latar
  `bg-*-50`, sedangkan teks `text-*-800/-900` (dan `-700` di
  workspace paket) diterangkan. Pill `bg-*-100` + `text-*-800`
  (Sukses/Dibatalkan) dan `bg-amber-100` + `text-amber-700` (Belum)
  menjadi teks pucat di atas latar pucat.
- **Perbaikan**: latar `bg-*-100` semantik (emerald/green,
  amber/yellow, rose/red, blue, indigo) kini ikut digelapkan di
  `full-dark.css`, dan padanannya di `spj-package-theme-fix.css`
  khusus penampilan dark — tema terang tidak diubah. Ini menyapu
  semua pill sejenis (status Laporan, OK/Belum/Dibatalkan tab
  Penomoran, Aktif/Nonaktif siswa, pill mirror ARKAS, dst.).
- **Verifikasi**: harness kaskade `app.css` asli pada penampilan
  dark — 6 varian pill (Sukses, Dibatalkan, kontrol -50, Belum,
  OK, Dibatalkan paket) terbaca dengan latar gelap tembus pandang
  dan teks pucat; `GuiAudit09To13SourceReadinessTest` 23/23 dan
  `ThemeEarlyInitTest` 3/3 hijau.

## Pemeliharaan murni upah tanpa bahan tidak lagi tercetak BAHAN (2026-12-11)

- **Keluhan operator**: paket BNU45 SDN 318 "Upah Pemeliharaan
  Lapangan Sekolah" (Rp 3.900.000, 3 pekerja, select Bahan kosong)
  tercetak sebagai BAHAN, padahal murni upah.
- **Akar masalah**: peran sisi bahan/upah hanya disimpulkan dari
  tautan transaksi lawan. Pemeliharaan mandiri tanpa tautan
  (select bahan dikosongkan, sisi upah memang transaksi itu sendiri)
  menghasilkan kedua tautan null, lalu `rabItemKind()` dan
  `maintenanceValueSplit()` jatuh ke bawaan "Bahan"
  (`JENIS_RAB` = Bahan, `NILAI_BAHAN` = bruto, `NILAI_UPAH` = 0).
- **Perbaikan**: `SpjMaintenanceDocumentContextService` kini
  menentukan peran pemeliharaan mandiri — daftar pekerja terisi
  berarti sisi upah; bila kosong, deteksi kata kunci uraian yang
  sama dengan form tautan (`detectRole()`, kini dipakai bersama
  `MaintenanceTransactionLinkController`); sisanya bahan. Atribut
  `maintenance_*_source_id` dan `maintenance_combined_amount`
  terisi dari transaksi itu sendiri, dan fallback
  `maintenanceValueSplit()`/`rabItemKind()` memakai penentuan yang
  sama. Paket bertautan bahan+upah tidak berubah perilakunya.
- **Verifikasi**: `MaintenanceDocumentContextTest` 3/3 (kasus
  mandiri upah meniru BNU45 + mandiri bahan),
  `MaintenanceTransactionLinkTest` 6/6,
  `SpjMaintenanceLinkWorkspaceTest` 3/3,
  `SpjDocumentGeneratorHardeningTest` 10/10, Pint lulus.

## Asersi basi tes GUI audit diluruskan (2026-12-11)

- **Kegagalan lama**: 1 tes di `GuiAudit09To13SourceReadinessTest`
  merah di `main` (disebut saat laporan radius textarea `76f6b09`).
  Sebabnya bukan regresi tampilan, melainkan dua asersi basi di
  `test_spj_workspace_does_not_pin_density_owned_tokens` terhadap
  `spj-workspace-standardization.css`: tes masih menuntut lantai
  sentuh `max(var(--profile-control-height), 2.75rem)` yang sengaja
  dicabut pada keputusan tinggi kontrol seragam 35px 2026-11-28,
  dan deklarasi scoped `--profile-control-radius: .5rem;` yang
  sengaja dihapus pada keputusan radius pil 999px 2026-11-28.
- **Perbaikan**: kedua asersi dibalik menjadi asersi negatif yang
  menjaga keputusan tersebut, ditambah asersi positif
  `min-height: var(--profile-control-height);`. Hanya berkas tes
  yang berubah; tidak ada perubahan perilaku aplikasi.

## Klik field tanggal kini membuka kalender (2026-12-11)

- **Keluhan operator**: field Tanggal invoice tidak menampilkan
  pilihan tanggal saat diklik. Pemeriksaan halaman asli (tab Isian
  Manual paket BNU48) + kode: semua input tanggal aplikasi memakai
  pembungkus yang sama (`resources/js/indonesian-date-input.js`) —
  field tampil sebagai teks `dd/mm/yyyy` + tombol ikon kalender;
  kalender hanya terbuka dari ikon, klik di badan field hanya
  menempatkan kursor ketik. Jadi semua input tanggal berperilaku
  sama, bukan kerusakan khusus Tanggal invoice.
- **Perbaikan**: klik pertama pada field tanggal kini ikut membuka
  kalender (`showPicker()`), tanpa memindah fokus dari field tampil
  agar ketik manual tetap jalan sesudah popup ditutup (Escape).
  Klik berikutnya saat field sudah fokus hanya menempatkan kursor,
  dan fokus keyboard (Tab) tidak membuka kalender. Tombol ikon tetap
  berfungsi seperti semula; `showPicker()` yang ditolak browser kini
  jatuh ke klik bawaan.
- **Verifikasi**: harness lokal (kaskade CSS + JS asli, markup panel
  Isian): klik pertama field → `showPicker` terpanggil 1×; klik kedua
  saat fokus → tidak terpanggil lagi; klik ikon → terpanggil; ketik
  manual `05/12/2026` → nilai native `2026-12-05`. Di PC:
  `git pull` + `npm run build`.

## Radius textarea dinormalkan — dikecualikan dari radius pil kontrol (2026-12-11)

- **Keluhan operator**: border radius textarea `payment_description`
  (Uraian pembayaran, panel Isian Manual paket) terlalu besar.
  Akar masalah: aturan blanket di `theme-profile-components.css`
  memaksa `border-radius: var(--profile-control-radius) !important`
  (999px, keputusan pil 2026-11-28) ke semua kontrol termasuk
  `.ui-textarea`/`main textarea` — pada kotak multi-baris sudutnya
  membulat berlebihan.
- **Perbaikan**: textarea dikeluarkan dari aturan pil dan diberi
  aturan sendiri
  `border-radius: min(var(--profile-control-radius), var(--profile-card-radius, 1rem)) !important`
  (`.ui-textarea`, `main textarea`, `textarea.form-control`);
  `.form-control` pada aturan pil menjadi `.form-control:not(textarea)`.
  Pengecualian yang sama diterapkan pada aturan radius Apple di
  `apple-theme-profiles.css` (komentar basi "radius 10px" diluruskan).
  Input/select/tombol tetap pil 999px. Berlaku untuk semua textarea
  aplikasi, bukan hanya `payment_description`.
- **Verifikasi**: harness CSS lokal mengimpor kaskade asli
  (`resources/css/app.css`) — computed `border-top-left-radius`
  textarea `.ui-textarea`/`.form-control`/polos = 16px, input
  `.ui-input` tetap 999px, sama pada tema bawaan dan `apple_light`;
  screenshot harness memperlihatkan sudut textarea normal di samping
  input pil. Panduan radius di `docs/CSS_USAGE_GUIDE.md` diperbarui.
  Di PC: `git pull` + `npm run build`.

## Perencanaan RKAS tahun berikutnya — Tahap 6: prioritas Rapor Pendidikan (2026-12-05)

- **Tahap 6 selesai**: penanda prioritas Rapor Pendidikan pada
  editor Perencanaan RKAS lewat service baru
  `RkasPlanRaporService`. Impor file Excel hasil aplikasi
  rekomendasi RKT/RKJP/ARKAS (sheet **ARKAS**): parser
  toleran mendeteksi baris header (label "Uraian Kegiatan
  ARKAS" + kolom kegiatan/jumlah/harga) pada 15 baris
  pertama, melewati baris TOTAL dan uraian kosong, membaca
  angka format id-ID. Baris rekomendasi dicocokkan ke item
  draf memakai kemiripan teks (Jaccard token) nama kegiatan
  + uraian — file rekomendasi tidak membawa kode
  kegiatan/rekening, jadi pencocokan kode hanya dipakai
  bila kolom kode ada di file; item cocok ditandai
  `priority_flag` (sumber item tidak berubah) dan tercatat
  audit `rapor_import`. Baris yang belum ada di draf tampil
  sebagai **daftar usulan dari rapor**; tombol Pakai mengisi
  formulir Tambah Item Manual (uraian, satuan, harga, volume
  bulan dari file) dengan `source=rapor` — kegiatan +
  rekening tetap dipilih operator dari master tahun
  sebelumnya, harga/volume dapat disesuaikan sebelum
  disimpan. Toggle penanda manual per item pada kolom Aksi
  (audit `item_priority`) menjadi cadangan untuk sekolah
  tanpa aplikasi rekomendasi.
- **Murni informatif**: penanda tampil sebagai badge
  "Prioritas Rapor" pada baris item + ringkasan "N item
  prioritas rapor senilai Rp X (Y% pagu)" pada kepala editor
  dan panel Prioritas Rapor Pendidikan. Penanda tidak
  memengaruhi validasi triwulan/juknis, tidak memblokir
  finalisasi, dan tidak mengubah volume/harga otomatis.
  Rencana final menolak impor dan toggle penanda.
- **Tes**: `RkasPlanRaporTest` 9 tes/44 asersi hijau (parser
  membaca sheet ARKAS + melewati TOTAL; tiga fixture sekolah
  SD 316/SD 318/SMPN 2 Ranto Baek; file tanpa header ARKAS
  ditolak; impor menandai item cocok tanpa mengubah angka;
  toggle manual; ringkasan prioritas; rencana final menolak
  impor + toggle; alur Livewire impor → Pakai usulan → item
  `source=rapor` berpenanda; toggle lewat editor); regresi
  gabungan `RkasPlan*` 45/292 + RkasPlanning 5/24 hijau;
  Pint + diff-check bersih. QA data asli salinan lokal
  (salinan 2026 → rencana 2027, 128 item, total tepat
  Rp 216.000.000): fixture dari 3 nama item nyata + 2 baris
  fiktif → 3 cocok & ditandai, 2 tampil usulan, ringkasan
  3 item Rp 650.000 (0,30% pagu), total draf tidak berubah;
  rencana QA dihapus kembali. QA visual browser tidak
  ditempuh (verifikasi lewat feature test + QA service pada
  data asli).

## Perencanaan RKAS tahun berikutnya — Tahap 5: ekspor Excel (2026-12-05)

- **Tahap 5 selesai**: ekspor Excel rencana RKAS lewat
  service baru `RkasPlanExcelService` (pola
  `RkasReportExcelService` + `RpdDisbursementExcelService`).
  Satu berkas XLSX dua sheet: **"Rencana RKAS {tahun}"**
  bentuk Kertas Kerja (kop surat dari Pengaturan Sekolah,
  judul + tahun anggaran + sumber dana + pagu, tabel
  hierarkis Program → Sub Program → Kegiatan → item dengan
  kolom per bulan + akumulasi TW1–TW4, baris JUMLAH vs
  Target Pagu/4 + Selisih, ringkasan juknis tiga persentase
  vs batas, blok tanda tangan Komite/Kepala Sekolah/
  Bendahara dari profil sekolah) dan **"Input ARKAS"**
  bentuk datar siap salin manual ke ARKAS Online (satu
  baris per item-per-bulan bervolume > 0: Program, Sub
  Program, Kegiatan, Kode Rekening, Uraian, Volume, Satuan,
  Harga Satuan, Jumlah, Bulan, Triwulan).
- **Rumus Excel**: jumlah triwulan item = jumlah 3 bulan;
  subtotal kelompok, JUMLAH, Selisih, jumlah + persentase
  juknis semuanya rumus atas sel item (bukan angka mati).
  Semua sel teks ditulis literal (`TYPE_STRING`) agar
  uraian diawali `=` tidak menjadi formula dan kode
  rekening tetap teks. File sementara dibersihkan saat
  gagal; unduhan menghapus file sesudah terkirim.
- **Penanda draf**: rencana berstatus draf berpenanda
  "DRAF — BELUM FINAL" pada judul sheet Kertas Kerja dan
  ringkasan selisih/juknis ditampilkan apa adanya; rencana
  final ekspor bersih tanpa penanda.
- **Jalur unduh**: route baru `GET /perencanaan-rkas/{id}/excel`
  (`rkas-plan.excel`, `RkasPlanController::excel`) dengan
  tombol **"Unduh Excel"** pada daftar rencana dan editor;
  ekspor tercatat audit (`rkas_plan`/`export`). Rencana
  hanya dapat diakses pada database sekolah aktif.
- **Tes**: `RkasPlanExcelTest` 5 tes hijau (hierarki +
  rumus + total seimbang = Pagu/4 per triwulan; ringkasan
  juknis cocok dengan mapper; sheet Input ARKAS hanya
  bulan bervolume > 0; penanda DRAF ada pada draf dan
  tidak ada pada final + teks `=` tetap literal; route
  mengunduh berkas + audit tercatat); regresi
  `RkasPlanTest` 8/26, `RkasPlanRecommendationTest` 7/58,
  `RkasPlanEditorTest` 8/58, `RkasPlanJuknisTest` 8/42,
  RkasPlanning 5/24, WebRouteSmoke 6/8 — gabungan 47/280
  hijau; Pint + diff-check bersih. QA data asli salinan
  lokal (salinan 2026 → rencana 2027, pagu Rp 216.000.000,
  128 item): JUMLAH Excel tepat Rp 216.000.000, akumulasi
  TW1–TW4 masing-masing tepat Rp 54.000.000 (selisih 0),
  juknis Excel = service (Honor 0,00%, Pemeliharaan
  14,01%, Buku Modal 22,73%), sheet Input ARKAS 248 baris
  = jumlah item-bulan bervolume > 0; rencana QA dihapus
  kembali. QA visual browser tidak ditempuh (verifikasi
  lewat feature test + QA service pada data asli).

## Perencanaan RKAS tahun berikutnya — Tahap 4: validasi juknis 20/20/20 (2026-12-05)

- **Tahap 4 selesai**: validasi juknis pada editor Perencanaan
  RKAS. Service baru `RkasPlanJuknisMapper` memetakan kode
  rekening → komponen (Honor pola `5.1.02.02.01.002X` maks
  20%, Pemeliharaan Sarpras `5.1.02.03.*` maks 20%,
  Penyediaan Buku Modal `5.2.05.XX.XX.XX` min 20% —
  keputusan Wilda 2026-12-05) mengikuti pola klasifikasi
  yang sudah terverifikasi (`bpkBelanjaCategory()`: awalan
  kode + null untuk yang tak terpetakan). Aturan disimpan
  pada tabel baru `rkas_plan_juknis_rules` (database sekolah,
  migrasi `2026_12_05_000003`, model `RkasPlanJuknisRule`):
  komponen, label, tipe cocok (awalan/kode persis), pola,
  batas persen + arah maks/min, urutan periksa, aktif —
  dapat diedit tanpa mengubah kode (pola
  `account_hierarchies`); nilai bawaan diisi migrasi, dan
  mapper jatuh ke aturan bawaan yang sama bila tabel
  kosong. UI edit aturan belum dibuat (di luar lingkup
  tahap ini; edit lewat database).
- **Snapshot komponen per item**: kolom `juknis_component`
  kini diisi saat item disalin dari rekomendasi
  (`RkasPlanRecommendationService`) dan saat item manual
  ditambah (`RkasPlanItemService`), agar angka validasi
  stabil dan dapat diaudit; item lama di-backfill migrasi
  yang sama, dan item tanpa snapshot dipetakan langsung
  dari kode rekeningnya saat ringkasan dihitung.
- **Panel juknis di editor** (bagian Validasi & Finalisasi):
  persentase ketiga komponen terhadap pagu tampil langsung
  saat mengedit (jumlah seluruh bulan item berkomponen ÷
  pagu), beserta jumlah item tak terpetakan. Selama draf
  pelanggaran tampil sebagai peringatan; **tombol Finalkan
  terblokir dan `RkasPlanService::finalize()` menolak**
  bila Honor > 20%, Pemeliharaan > 20%, atau Buku Modal
  < 20% (juknis tidak boleh dilanggar).
- **Fixture test lama disesuaikan**: finalisasi yang
  seharusnya berhasil pada `RkasPlanTest`,
  `RkasPlanRecommendationTest`, dan `RkasPlanEditorTest`
  kini memakai campuran item yang patuh juknis (buku modal
  ≥ 20%) — perilaku baru memang menolak finalisasi yang
  melanggar.
- **Tes**: `RkasPlanJuknisTest` 8 tes/42 assertion hijau
  (batas pola 002X dan kode mirip bukan honor; 5.2.02
  bukan buku modal; blokir final untuk ketiga pelanggaran;
  final lulus saat patuh; persentase berubah saat
  volume/harga diubah; snapshot terisi saat salin +
  tambah manual; aturan dapat diedit lewat tabel);
  regresi `RkasPlanTest` 8/26, `RkasPlanRecommendationTest`
  7/58, `RkasPlanEditorTest` 8/58, RkasPlanning 5/24,
  WebRouteSmoke 6/8 — gabungan 42/216 hijau; Pint +
  diff-check bersih. QA data asli salinan lokal (salinan
  2026 → rencana 2027, pagu Rp 216.000.000, 128 item):
  Honor Rp 0 (0,00%), Pemeliharaan Sarpras Rp 30.265.000
  (14,01%), Buku Modal Rp 49.098.000 (22,73%), tak
  terpetakan 83 item Rp 136.637.000 — lulus juknis;
  rencana QA dihapus kembali. QA visual browser tidak
  ditempuh (verifikasi lewat feature test + QA service).

## Perencanaan RKAS tahun berikutnya — Tahap 3: editor + distribusi sama rata (2026-12-05)

- **Tahap 3 selesai**: tombol **"Buka Editor"** pada daftar rencana
  membuka komponen Livewire baru `RkasPlanEditor` — pohon
  Program → Sub Program → Kegiatan → item (pola
  `RkasBudgetWorkspace`) dengan edit volume per bulan
  (`vol_b01..b12`) dan harga satuan langsung pada tabel
  (tersimpan saat blur), tambah item manual (kegiatan +
  rekening dari master tahun basis: normalisasi
  `arkas_rkas_items` + referensi mirror, dilengkapi item yang
  sudah ada pada rencana), dan hapus item. Service baru
  `RkasPlanItemService` (CRUD item + master + kelengkapan)
  dan `RkasPlanBalancerService` (ringkasan triwulan, saran
  pindah/pecah, terapkan); semua mutasi hanya pada rencana
  draft dan tercatat audit (`item_add`, `item_update`,
  `item_delete`, `item_move`, `item_split`).
- **Panel akumulasi per triwulan** selalu terlihat di editor:
  total berjalan TW1–TW4 vs target Pagu/4 (kelebihan merah,
  kekurangan kuning, pas hijau) + total keseluruhan vs pagu.
- **Alat penyeimbang sebagai saran** (tidak ada perubahan
  diam-diam): peringatan kelebihan/kekurangan + item terbesar
  pada triwulan kelebihan; saran pindah item utuh (jumlah
  paling dekat ≤ kelebihan dan ≤ kekurangan); saran pecah
  item (volume = kebutuhan/harga, dibulatkan 2 desimal, dari
  item terbesar triwulan sumber; total item tidak berubah).
  Pratinjau menampilkan akumulasi sesudah diterapkan sebelum
  operator menekan Terapkan.
- **Finalisasi diperketat**: selain kesamaan akumulasi
  triwulan, `RkasPlanService::finalize()` kini menolak
  rencana yang belum lengkap (item tanpa rekening/satuan/
  harga, triwulan kosong, rencana tanpa item) lewat
  `RkasPlanItemService::completenessIssues()`. Tombol
  Finalkan di editor hanya aktif bila kelengkapan lulus dan
  keempat triwulan tepat sama; rencana final tampil
  baca-saja, buka kembali tercatat audit.
- **Perbaikan lazy loading**: aplikasi menonaktifkan lazy
  loading di luar production; akses relasi pada service
  fitur ini kini eager-load eksplisit (`loadMissing`) —
  termasuk satu titik lama di
  `RkasPlanRecommendationService::resolveBaseYear()` yang
  ditemukan saat QA Tahap 3.
- **Tes**: `RkasPlanEditorTest` 8 tes/58 assertion hijau
  (edit volume mengubah akumulasi; tambah/hapus item manual
  + master; saran+terapkan pindah; saran+terapkan pecah
  termasuk pembulatan 2 desimal — total item tetap;
  finalisasi menolak tidak seimbang dan tidak lengkap;
  rencana final terkunci dari semua perubahan item; alur
  Livewire editor penuh). Regresi `RkasPlanTest` 8/26,
  `RkasPlanRecommendationTest` 7/58 (fixture item dilengkapi
  `account_code` mengikuti aturan kelengkapan baru),
  `RkasPlanningSuggestionTest` + `RkasPlanningUiTest` 5/24,
  `WebRouteSmokeTest` 6/8 hijau — gabungan 34 passed/174
  assertions; Pint + `git diff --check` + `view:cache`
  bersih. QA data asli salinan lokal (128 item hasil salinan
  2026, pagu Rp 216.000.000): ketidakseimbangan buatan
  TW1 +Rp3.500/TW2 −Rp2.000 terdeteksi, saran pecah
  Teralis Jendela 0,01 unit (Rp3.500) diterapkan dengan
  total item tetap Rp6.303.500 dan TW1 kembali pas;
  finalisasi yang belum seimbang ditolak; rencana QA
  dihapus kembali. QA visual browser tidak ditempuh —
  verifikasi lewat feature test Livewire + QA service +
  smoke server (route terproteksi login).
- **Berikutnya**: Tahap 4 validasi juknis 20/20/20. Di mesin
  pengguna sesudah push: `git pull` (tidak ada migrasi baru
  pada tahap ini).

## Perencanaan RKAS tahun berikutnya — Tahap 2: rekomendasi tahun lalu (2026-12-05)

- **Tahap 2 selesai**: tombol **"Salin dari tahun {basis}"** pada
  halaman Perencanaan RKAS menyalin seluruh item tahun basis (tahun
  terakhir sebelum tahun target pada sumber dana yang sama yang
  memiliki data anggaran) menjadi baris rencana lewat service baru
  `RkasPlanRecommendationService`. Prioritas sumber mengikuti pola
  `RkasPlanningSuggestionService::build()`: tabel normalisasi
  `arkas_rkas_items` utama; snapshot mirror tersaring revisi
  (`ArkasMirrorBudgetService::snapshot()` + `latestRevisionId()`)
  hanya fallback bila normalisasi kosong — mirror mentah tidak
  pernah dijumlahkan tanpa filter revisi. Penyalinan menolak
  berjalan (pesan jelas) bila tidak ada data tahun sebelumnya.
- **Penempatan awal per bulan** mengikuti distribusi bulanan tahun
  lalu (`rapbs_periode`, id_periode 81–92); bila rincian bulanan
  tidak tersedia, volume triwulan payload dibagi rata ke 3
  bulannya (bulan ketiga menampung sisa pembulatan). Salinan ulang
  mengganti item bersumber tahun lalu; item manual tidak disentuh.
- **Penanda serapan**: migrasi sekolah baru menambah kolom snapshot
  `absorption_percent` pada `rkas_plan_items` (persen realisasi BKU
  tahun basis per item; null bila data realisasi tidak tersedia —
  tanpa penanda). Item serapan 0% ditandai visual pada ringkasan
  rencana, tidak otomatis dibuang.
- **Faktor kenaikan harga**: panel pratinjau total sebelum/sesudah
  + terapkan; hanya item tahun lalu (dihitung ulang dari
  `source_unit_price`, rupiah penuh), persen tersimpan pada
  rencana, tercatat audit (`copy_recommendation`,
  `price_increase`).
- **Tes**: `RkasPlanRecommendationTest` 7 tes/58 assertion hijau
  (penyalinan normalisasi: total = pagu tahun basis, hierarki utuh,
  distribusi bulanan + cadangan triwulan, serapan 100/50/0%;
  salinan ulang mengganti; pratinjau/terapkan kenaikan hanya item
  tahun lalu; fallback snapshot mirror tersaring revisi; penolakan
  tanpa data basis; rencana final ditolak; alur Livewire);
  regresi `RkasPlanTest` 8/26, `RkasPlanningSuggestionTest` +
  `RkasPlanningUiTest` 5/24, `WebRouteSmokeTest` 6/8 hijau; Pint +
  `git diff --check` + `view:cache` bersih. QA data asli salinan
  lokal (SD Negeri 316): 128 item tahun 2026 tersalin, total tepat
  Rp 216.000.000, 15 item serapan 0%, akumulasi triwulan hasil
  salinan tepat sama rata; rencana QA dihapus kembali.
- **Berikutnya**: Tahap 3 editor + distribusi sama rata. Di mesin
  pengguna sesudah push: `git pull` (migrasi sekolah berjalan
  otomatis saat sekolah aktif dibuka).

## Perencanaan RKAS tahun berikutnya — Tahap 1: fondasi data + pagu (2026-12-05)

- **Fitur baru (instruksi Wilda 2026-12-05)**: halaman **Perencanaan RKAS**
  (`/perencanaan-rkas`, menu di bawah Saran Perencanaan) untuk menyusun
  rencana RKAS tahun berikutnya sebelum diinput manual ke ARKAS Online.
  Rancangan lengkap disepakati Wilda (pagu manual per sekolah + sumber
  dana, wajib habis dibagi 4; perencanaan per bulan dengan akumulasi
  triwulan sama rata; rekomendasi dari data tahun sebelumnya; juknis
  20/20/20 memblokir finalisasi; rekomendasi Rapor Pendidikan hanya
  rekomendasi) dan dikerjakan bertahap.
- **Tahap 1 selesai**: migrasi sekolah `rkas_plans` + `rkas_plan_items`
  (volume per bulan `vol_b01..vol_b12`, status draft/final, jejak audit
  `created_by`/`updated_by`/`finalized_at`), model `RkasPlan`/
  `RkasPlanItem`, service `RkasPlanService` (CRUD, validasi pagu wajib
  habis dibagi 4, finalisasi terblokir sampai selisih akumulasi
  keempat triwulan tepat 0, hanya satu rencana final per tahun +
  sumber dana, buka kembali teraudit lewat `OperationalAuditService`),
  komponen Livewire `RkasPlanManager` (daftar + form buat/ubah rencana:
  tahun target + sumber dana, pagu pola ribuan id-ID, faktor kenaikan
  harga, judul, catatan). Rencana adalah draf milik Rekon; tidak
  menulis ke mirror ARKAS.
- **Tes**: `RkasPlanTest` 8 tes/26 assertion hijau (CRUD, isolasi
  konteks tahun + sumber dana, pagu tidak kelipatan 4 ditolak,
  finalisasi seimbang + kunci + buka kembali, satu final per konteks,
  Livewire buat rencana, halaman render); regresi terkait
  `RkasPlanningSuggestionTest` + `RkasPlanningUiTest` 5/24 dan
  `WebRouteSmokeTest` 6/8 hijau; Pint + `git diff --check` bersih;
  `view:cache` bersih. QA di mesin P.A (salinan QA lokal).
- **Berikutnya**: Tahap 2 rekomendasi tahun lalu (penyalinan dari
  `arkas_rkas_items`), Tahap 3 editor + distribusi sama rata, Tahap 4
  validasi juknis, Tahap 5 ekspor Excel, Tahap 6 prioritas Rapor
  Pendidikan, Tahap 7 SSH (menyusul, menunggu dinas). Di mesin
  pengguna sesudah push: `git pull` (migrasi sekolah berjalan otomatis
  saat sekolah aktif dibuka).

## Perbaikan klasifikasi Belanja Jasa di Laporan BPK: seluruh 5.1.02.02 adalah Jasa (2026-12-05)

- **Temuan AMWAL (2026-12-05) dari BPK Triwulan III SDN 309 Manisak:**
  Belanja Jasa tercetak hanya Rp 4.050.000 dan Persediaan membengkak
  Rp 22.620.000. Penelusuran BKU TW III sekolah itu membuktikan total
  kelompok rekening 5.1.02.02 sebesar Rp 12.660.000 (8 bukti), dengan
  rincian: 0031 Rp 2.250.000 + sub 02.04 Rp 1.800.000 (sudah masuk
  Jasa), 0063 telepon Rp 1.560.000 (sudah masuk seksi Koran/Listrik/
  Air/Telepon, cocok persis), dan **0026 Rp 2.400.000 + 0027
  Rp 2.400.000 + 0030 Rp 2.250.000 = Rp 7.050.000 yang hilang dari
  Jasa**.
- **Akar masalah:** `SpjPeriodicReportPrintService::bpkBelanjaCategory()`
  hanya mengakui kode `5.1.02.02.01.0013`, `...0031`, dan sub
  `5.1.02.02.04` sebagai Jasa; kode 5.1.02.02 lain jatuh ke tangkapan
  umum `5.1.*` → Persediaan.
- **Perbaikan:** seluruh awalan `5.1.02.02` kini masuk Jasa; pengecualian
  hanya `5.1.02.02.01.0063` (jasa telepon) yang tetap di seksi Koran/
  Listrik/Air/Telepon sesuai format dinas. Dampak terverifikasi pada
  angka SDN 309 TW III: Jasa Rp 4.050.000 → **Rp 11.100.000**,
  Persediaan Rp 22.620.000 → **Rp 15.570.000**; total Belanja
  Operasional dan saldo akhir tidak berubah. Payload yang sama dipakai
  ekspor Excel BPK, jadi keduanya ikut terkoreksi.
- **Tes:** `BpkDinasFormatTest` 8 tes/104 assertion hijau, termasuk tes
  baru `test_bpk_all_510202_codes_count_as_jasa_except_0063_telepon`
  yang meniru pola bukti SDN 309 (0026/0027/0030/02.04/0063); paket
  terkait (PeriodicReport/KertasKerja/SchoolBankAccount) 38 tes/255
  assertion hijau; Pint lulus.
- **Lanjutan (2026-12-05): Konsumsi 0055 ikut bocor ke Persediaan.**
  `bpkBelanjaCategory()` hanya memetakan `5.1.02.01.01.0052` ke seksi
  Makan dan Minum, sedangkan `...0055` (Makanan dan Minuman pada
  Fasilitas Pelayanan Urusan Pendidikan) jatuh ke Persediaan — padahal
  ketetapan pengguna untuk Konsumsi (grup Kertas Kerja dan
  `RpdDisbursementService::CONSUMPTION_CODES`) adalah 0052 + 0055.
  Kini keduanya masuk `makan`. Tes baru
  `test_bpk_konsumsi_codes_0052_and_0055_count_as_makan`;
  `BpkDinasFormatTest` 9 tes/107 assertion hijau, Pint lulus.
  **Disamakan sekalian atas keputusan pengguna (2026-12-05):** kode
  makanan/minuman Bagan Akun Standar lain — 0053 (Jamuan Tamu), 0056
  (Urusan Kesehatan), 0057 (Urusan Sosial), 0058 (Aktivitas Lapangan)
  — kini juga masuk seksi Makan dan Minum di BPK, memakai pembeda
  tunggal `itemRecapIsKonsumsi()` yang sama dengan Laporan BHP
  (satu-satunya daftar kode konsumsi di PrintService, agar tidak
  menyimpang lagi). 0054 (Penambah Daya Tahan Tubuh) bukan makanan/
  minuman dan tetap Persediaan. Tes konsumsi diperluas mencakup
  keenam kode + pengecualian 0054; `BpkDinasFormatTest` 9 tes/107
  assertion hijau, paket terkait 37 tes/244 assertion hijau, Pint
  lulus.

## Teks rincian di daftar Persiapan menjadi link modal rincian barang (2026-12-04)

- **Permintaan AMWAL (2026-12-04):** pada kolom Kategori/Rincian di
  daftar Persiapan (`/spj` tab Persiapan), tulisan rincian dijadikan
  link yang menampilkan modal berisi rincian barang dari paket SPJ.
- Teks "N rincian" kini berupa tombol bergaya link (aksen tema, garis
  bawah titik) selama transaksi punya rincian; klik membuka modal
  "Rincian Barang" (pola visual panel Rincian Paket: nomor urut,
  deskripsi dengan fallback SiPlah yang sama, Volume/Satuan/Harga/Rek,
  jumlah per baris, total di kaki modal). Tutup lewat tombol ✕/Tutup,
  klik backdrop, atau Esc. Transaksi tanpa rincian tetap teks biasa.
- Implementasi: `SpjPreparationFilter::openItems()/closeItems()`
  menyimpan snapshot array di properti `itemsModal`;
  `SpjWorkspaceUseCase::preparationTransactionWithItems()` memuat satu
  transaksi pada konteks aktif (`forSpjContext` + join kas umum +
  `preloadMirrorSource`), jadi modal tidak bisa membaca transaksi di
  luar tahun ajaran/sumber dana aktif.
- **Perbaikan akar terkait:** `items_count` pada daftar Persiapan
  selama ini selalu kosong — `withCount('items')` di
  `preparationData()` tertimpa `select('transactions.*')` yang dipanggil
  sesudahnya. Urutan dibalik (select dulu, lalu withCount) sehingga
  angka jumlah rincian kini tampil dan syarat tombol "Aksi"
  (`spjPackage || items_count`) bekerja untuk transaksi belum berpaket
  yang sudah punya rincian.
- Bukti: `SpjPreparationItemsModalTest` 2/10 hijau (link ter-render,
  isi modal, total, tutup modal, dan transaksi luar konteks ditolak);
  `SpjPreparationFilterTest` + `SpjTabFiltersLivewireTest` hijau
  dijalankan per berkas. QA visual dump HTML komponen (daftar + modal
  terbuka) terverifikasi. Catatan lingkungan sandbox: menjalankan
  `SpjPreparationFilterTest` dan `SpjTabFiltersLivewireTest` dalam satu
  proses membangkitkan `database is locked` pada `testing.sqlite` —
  terkonfirmasi pra-ada di basis bersih `57b7c64`, bukan dari perubahan
  ini.

## Kolom NO dan TANGGAL Laporan BPK rata tengah (2026-12-04)

- **Permintaan AMWAL (2026-12-04):** kolom NO dan TANGGAL pada tabel
  DATA REALISASI KEUANGAN Laporan BPK (bpk_bos) dibuat rata tengah.
- Aturan CSS terlingkup `.report-table.bpk-dinas-table` ditambahkan di
  `document-styles.blade.php` mengikuti pola per-tabel yang sudah ada
  (bku-table/k7-table): `td/th:nth-child(1)` dan `:nth-child(3)`
  menjadi `text-align: center` — header dan semua sel isi, termasuk
  baris seksi bernomor yang sebelumnya rata kanan lewat kelas
  `integer`. Kolom KETERANGAN, MASUK, KELUAR, dan SALDO tidak berubah;
  lebar kolom, urutan, isi, dan logika data tidak berubah.
- Excel BPK (`writeBpk`) hanya menulis ringkasan Uraian/Jumlah tanpa
  kolom NO/TANGGAL, jadi tidak ada perubahan di Excel.
- Bukti: `BpkDinasFormatTest` ditambah assertion bahwa aturan rata
  tengah kolom 1 dan 3 termuat di halaman cetak; QA visual dump HTML
  cetak tahunan terverifikasi kolom NO/TANGGAL rata tengah dan kolom
  angka tetap rata kanan.

## Perbaikan Laporan BPK (bpk_bos) mengikuti format dinas + Nomor Rekening Sekolah (2026-12-04)

- **Permintaan AMWAL (2026-12-04):** periksa dan perbaiki Laporan
  Periode > BPK untuk triwulan, semester, dan tahunan mengikuti format
  resmi `316_FORMAT_BPK_2026` (SDN 316 Ranto Panjang), lalu tambahkan
  kolom nomor rekening pada panel Pengaturan Identitas Sekolah.
  Basis `origin/main@38fd92b` (fetch sebelum mulai), branch
  `fix/bpk-laporan-periode`. Total aritmetika lama sudah benar; yang
  diperbaiki adalah tanggal, agregasi, kelengkapan rincian per dana,
  dan label resmi.
- **Tanggal saldo akhir = akhir periode** (tahunan 31-12, semester
  30-06/31-12, triwulan akhir triwulan), bukan lagi tanggal transaksi
  terakhir. Label seksi memakai redaksi resmi: "SALDO AWAL 01 <BULAN
  AWAL PERIODE>" dan "SALDO AKHIR <DD BULAN YYYY> (TOTAL)"; judul
  menjadi "REKAP REALISASI PENGGUNAAN DANA BOSP ...".
- **Bunga bank diagregat per sub-periode** (dulu satu baris per record
  mirror sehingga berduplikat dan banyak nol): triwulan/bulanan per
  bulan ("Bulan X YYYY", tanggal akhir bulan), semester per triwulan,
  tahunan per semester; semua sub-periode tampil, nol tampil "-".
  Seksi 3g Beban Bunga Bank memakai baris agregat yang sama.
- **Rincian per dana lengkap tiga bucket** — Reguler/Kinerja/Afirmasi —
  diklasifikasikan dari nama FundSource baris kas (mengandung
  AFIRMASI/KINERJA; selain itu Reguler), menggantikan saringan pilihan
  dana lama yang menyembunyikan Afirmasi dari rincian walau terhitung
  di total (kasus lapangan: KIB B selisih Rp 5.000.000 dan KIB E
  Rp 25.000.000 Afirmasi tak terrincikan). Berlaku untuk saldo awal
  bank, pencairan, semua kategori belanja operasional, dan KIB B/C/E;
  KIB C kini dirender dengan rincian dana (sebelumnya tanpa rincian).
  BPK selalu merekap semua dana sekolah (format rekap utuh), tidak
  lagi dibatasi pilihan dana hub.
- **Baris pencairan berlabel resmi:** Reguler berlabel semester
  pencairannya (SEMESTER I/II per tanggal cair), Kinerja/Afirmasi
  berlabel sumber dana; semua tanggal DD-MM-YYYY (teks uraian BKU
  mentah dan tanggal ISO tidak lagi tercetak). Dana tanpa pencairan
  tetap tampil satu baris.
- **Saldo akhir:** rincian Kas Bank/Kas Tunai dari record Saldo Awal
  periode berikutnya bila ada; bila tidak ada, Kas Bank = total saldo
  akhir dan Kas Tunai kosong (sesuai format resmi). Rantai saldo awal
  antarperiode diverifikasi tes (awal TW II = akhir TW I).
- **Setor Tunai bukan pendapatan** (pergeseran tunai ke bank): baris
  tampil kosong; docblock lama yang mengklaim sebaliknya dikoreksi.
- **Keterbatasan data yang dipertahankan:** pemisahan Pemeliharaan
  "menambah nilai" vs "tidak menambah nilai" tidak punya penanda di
  data kas/mirror mana pun, jadi seluruh pemeliharaan tetap di jenis
  2 dan jenis 1 tampil "-" (konvensi lama yang disengaja), dengan
  enam sub-baris jenis 1 terrender "-".
- **Nomor Rekening Sekolah (perintah AMWAL 2026-12-04):** kolom baru
  `school_profiles.bank_account_number` (migrasi sekolah
  `2026_12_04_000001`, berjalan otomatis via SchoolDatabaseManager —
  PC cukup `git pull`). Isian "Nomor Rekening Sekolah" ditambahkan di
  panel Pengaturan Sekolah (seksi Penandatangan Dokumen, dekat data
  bendahara), disimpan lewat `SchoolConfigurationController::
  updateProfile` bersama field profil lain. Cetak BPK baris DATA
  SEKOLAH no. 7 menampilkan nilainya; kosong → placeholder titik-titik
  resmi seperti sebelumnya. Excel BPK tidak punya blok DATA SEKOLAH
  (hanya total), jadi tidak berubah.
- **422 triwulan/semester tanpa `periode_laporan` adalah perilaku
  global by-design** (semua laporan berkala; tautan hub dan halaman
  cetak selalu membawa parameter) — tidak diubah. Render BPK
  triwulan periode 1–4, semester 1–2, dan tahunan diverifikasi lokal
  dengan parameter sah.
- **Tes:** `BpkDinasFormatTest` diperluas (fixture multi-dana:
  pencairan Kinerja + Afirmasi, bunga multi-entri per bulan termasuk
  nol, KIB B Kinerja, KIB E Afirmasi) — 7 tes/96 assertion; tes baru
  `SchoolBankAccountSettingsTest` (alur simpan dari panel pengaturan →
  tercetak di BPK; 1 tes/11 assertion). Paket terkait Laporan Periode
  hijau: 89 tes/836 assertion + UI/route/sidebar 37 tes. QA visual
  lokal (dump HTML + Playwright) untuk tahunan, TW I, TW IV, semester
  I: struktur, label, dan angka sesuai format resmi. Satu kegagalan
  pra-ada tidak terkait: `GuiAudit09To13SourceReadinessTest` soal CSS
  workspace — gagal identik di basis `38fd92b` tanpa perubahan ini.

## Lupa kata sandi dari halaman login (2026-11-29)

- **Permintaan Wilda (2026-11-29):** proses lupa kata sandi dari halaman
  login. Basis `origin/main@c93aea4` (fetch sebelum mulai; tanpa commit
  rekan baru). Tautan "Lupa kata sandi?" di halaman login ternyata sudah
  ada dan aktif otomatis begitu route `password.request` tersedia —
  tidak perlu diubah.
- **Alur (password broker Laravel, tabel `password_reset_tokens` yang
  sudah ada sejak migrasi central):** `GET /lupa-kata-sandi`
  (`password.request`) → `POST /lupa-kata-sandi` (`password.email`,
  throttle 5:1) mengirim email tautan reset bertoken (kedaluwarsa
  60 menit + throttle broker 60 detik dari `config/auth.php`) →
  `GET /atur-ulang-kata-sandi/{token}` (`password.reset`) →
  `POST /atur-ulang-kata-sandi` (`password.update`, throttle 5:1,
  kata sandi baru `min:12` + konfirmasi mengikuti aturan setup/kelola
  pengguna) → token hangus, `remember_token` dirotasi, diarahkan ke
  login dengan pesan sukses. Controller baru
  `PasswordResetController` mengikuti pola `LoginController` (termasuk
  redirect ke `/setup` bila belum ada pengguna).
- **Keamanan:** pesan sesudah minta tautan selalu netral ("Jika email
  tersebut terdaftar, ...") untuk semua hasil broker — tidak
  membocorkan email terdaftar maupun status throttle broker. Catatan:
  throttle route 5:1 memakai ember bersama per IP (kunci Laravel
  domain+IP), jadi percobaan login dan permintaan reset berbagi kuota
  5/menit — perilaku yang sudah ada sejak login, bukan baru.
- **Email:** notifikasi kustom `ResetPasswordNotification` berbahasa
  Indonesia (subjek "Atur Ulang Kata Sandi SPJ BOSP", sapaan nama
  pengguna, tombol aksi, keterangan kedaluwarsa dari config);
  `User::sendPasswordResetNotification()` diarahkan ke notifikasi ini.
  Dua sisa frasa template bawaan ("If you're having trouble clicking…",
  "All rights reserved.") diterjemahkan lewat `lang/id.json` yang sudah
  ada. **Pengiriman nyata bergantung konfigurasi `MAIL_*` di mesin
  pengguna:** bawaan `MAIL_MAILER=log` hanya menulis email ke
  `storage/logs` (tidak terkirim); untuk terkirim perlu
  `MAIL_MAILER=smtp` + host/port/kredensial + `MAIL_FROM_ADDRESS`
  valid (komentar ditambahkan di `.env.example`; `.env` produksi tidak
  diubah).
- **Tampilan:** dua halaman baru memakai layout publik + kartu kaca
  split-screen yang sama dengan login (`cardClass=auth-login-surface`,
  pil 35px, token tema; tanpa warna literal). CSS
  `auth-login-standardization.css` hanya diperluas: padding kanan
  tombol tampil/sembunyi untuk dua field kata sandi baru + kotak status
  sebaris `.auth-login-status` bertoken aksen.
- **Perbedaan dokumentasi-vs-aplikasi yang dicatat:** konfigurasi broker
  di `config/auth.php` sudah mengantisipasi fitur ini tetapi route/
  controller/view/notifikasi belum ada; `lang/id/passwords.php` tidak
  ada sehingga pesan status broker dirender sebagai kunci mentah —
  controller memetakan status ke kalimat Indonesia sendiri (pola yang
  sama dengan pesan galat login).
- **Verifikasi QA lokal (clone QA, mailer log):** alur ujung-ke-ujung
  di Chrome headless — tautan login menunjuk `/lupa-kata-sandi`;
  email terdaftar menerima tautan (dibaca dari log mail, isi email
  bahasa Indonesia); atur kata sandi baru berhasil → login kata sandi
  baru masuk Pilih Sekolah, kata sandi lama ditolak; token bekas
  ditolak; email tak terdaftar menampilkan pesan netral yang sama
  persis. Tes baru `PasswordResetTest` 9 lulus/36 assertions;
  `LoginPageUiTest` 1 lulus sesudah dua asersi teks lama diselaraskan
  ke judul hasil desain ulang ("Selamat Datang di SPJ BOSP" — tes itu
  gagal sejak desain ulang login 4bf355f, bukan regresi pekerjaan
  ini). Pint bersih, `npm run build` + `theme:qa` + `density:qa`
  lulus, `git diff --check` bersih. Kata sandi akun QA dikembalikan
  ke semula sesudah QA.
- Sesudah `git pull` di mesin pengguna: `npm run build` (tanpa
  migrasi), lalu pastikan konfigurasi `MAIL_*` bila ingin email reset
  benar-benar terkirim. Belum di-commit/push saat entri ini ditulis —
  menunggu persetujuan Wilda.

## Penyederhanaan menu Tahap 1: RPD bermenu sendiri, konfigurasi ke Administrasi, Reset Database keluar dari sidebar (2026-11-29)

- **Permintaan Wilda (2026-11-29):** kerjakan Tahap 1
  usulan analisis workflow & menu
  (`analisis-workflow-menu-rekon-2026-11-29.md`, U1/U8/
  U11/U12/U7). Basis `origin/main@3848876` (fetch sebelum
  mulai; tanpa commit rekan baru). Hanya menu/label/
  tautan — nama route tidak berubah.
- **U1 RPD bermenu sendiri:** item "RPD Pencairan" di
  grup SPJ & Laporan (sub-judul Laporan, sesudah Laporan
  Periode), route sama `spj.periodic-reports.rpd.index`;
  breadcrumb halaman RPD kini "RPD Pencairan" (+
  "Rincian RPD" pada detail), bukan lagi "Laporan
  Periode".
- **U8 konfigurasi satu grup:** Template Dokumen +
  Format Penomoran pindah dari grup SPJ & Laporan ke
  grup Administrasi (sub-judul "Dokumen & Penomoran");
  guard peran sama (Template admin, Format
  operator+admin); grup yang terbuka otomatis +
  breadcrumb mengikuti grup baru.
- **U12 Reset Database keluar dari menu harian:** item
  sidebar dihapus; fungsi tetap terjangkau dari tombol
  "Reset database" di halaman Database Aktif (sudah
  ada); menu Database Aktif tetap menyala pada halaman
  reset.
- **U11 istilah:** label menu + breadcrumb "Data Hasil
  Sinkron" → "Data Sinkronisasi" (kanonis, selaras
  lapisan `ui-language`); ejaan tab "Attribut SPJ" →
  "Atribut SPJ" (label saja, id tab `atribut` tetap).
  Istilah sinkron ARKAS (U2) dan Audit Mirror (U5)
  adalah Tahap 2 — tidak disentuh.
- **U7 tautan silang penomoran:** tab Penomoran Paket
  menautkan "Penomoran massal per triwulan →" dan
  halaman Penomoran SPJ menautkan balik ke tab
  Penomoran pada Paket SPJ; logika kedua rumah tidak
  digabung.
- **Verifikasi:** QA visual lokal mesin P.A (Chrome
  headless, data cadangan SD 316): sidebar sebelum/
  sesudah, klik RPD mendarat di daftar RPD, tombol
  reset ada di Database Aktif, tautan silang tampil di
  halaman massal. Tes: SidebarNavigationPlacement +
  SidebarRoleVisibility + SpjReportSidebarNavigation
  11 lulus; RpdDisbursement + navigasi paket 22 lulus;
  SpjPackagePeriodFilter 6 lulus. Dua kegagalan lama
  yang tidak terkait (GuiAudit09To13 meng-assert
  `max(var(--profile-control-height), 2.75rem)` dan
  TopProgressTest meng-assert `--ui-table-radius: 0` —
  keduanya tidak ada di CSS basis 3848876) dicatat,
  bukan regresi perubahan ini. `npm run build` +
  `theme:qa` + `density:qa` lulus; `git diff --check`
  bersih. Pint tidak dijalankan (perubahan murni
  Blade, tanpa berkas PHP).
- **Dokumentasi:** `GUI_RUNTIME_QA.md` istilah "Data
  Hasil Sinkron" → "Data Sinkronisasi" (2 tempat).
  `USER_SCENARIOS.md` tidak menyebut struktur menu yang
  berubah; ketertinggalannya (±7 minggu, belum memuat
  RPD) dicatat di laporan analisis, bukan bagian
  Tahap 1.
- **Belum commit/push** — menunggu persetujuan push.
  Sesudah push: di mesin pengguna cukup `git pull` +
  `npm run build` (tanpa migrasi).

## Data Sinkronisasi: rancang ulang halaman ringkasan menjadi daftar compact (2026-11-29)

- **Permintaan Wilda (2026-11-29):** halaman Data
  Sinkronisasi dirancang ulang karena dinilai terlalu
  ribet.
- **Rancang ulang:** halaman ringkasan (`/data-sinkron`)
  tidak lagi memakai grid statistik (Kelompok
  Tabel/Tabel Terdaftar/Mode Tampilan) dan grid kartu
  per tabel. Daftar tabel kini dirender komponen
  Livewire `SyncedDataNavigation` sebagai daftar compact
  berkelompok: pita kelompok `--ui-surface-soft` (nama
  kelompok + jumlah tabel + total baris) dan baris
  ringkas per tabel (label, jumlah baris, "Lihat
  data →") menuju halaman detail.
- **Filter kelompok + pencarian:** komponen mendapat
  properti `group` + `setGroup()`; tombol kelompok
  (Semua + per kelompok) menyaring daftar secara live,
  digabung pencarian label yang sudah ada. Pada halaman
  detail, tombol kelompok tetap berupa tautan kembali
  ke ringkasan.
- **Select kelompok berbadge (lanjutan, instruksi Wilda
  2026-11-29):** deretan chip kelompok di samping kolom
  pencarian diganti satu dropdown searchable canonical
  (`x-ui.searchable-select`, `wire-model="group"`, trigger
  pil 35px) dengan pilihan "Semua (22)" + per kelompok
  berlabel jumlah tabel (mis. "REFERENSI / MASTER (7)").
  Perilaku filter tidak berubah. Pada halaman detail,
  memilih kelompok pada select mengarahkan kembali ke
  ringkasan terfilter (`?group=...`, dibaca `mount()`).
  Terverifikasi QA visual lokal: trigger 320×35px,
  dropdown berisi 6 pilihan berjumlah, pilih kelompok
  menyaring (7 baris), pencarian + kelompok menyaring
  (1 baris), detail utuh, redirect dari detail ke
  ringkasan terfilter benar.
- **Partial lama:** `synced-data/partials/navigation.blade.php`
  tidak lagi dipakai (sebelumnya disembunyikan lewat
  `<style>` inline pada halaman) — kini dikosongkan
  menjadi komentar penjelas; penghapusan berkasnya
  menunggu `git rm` manual karena push snapshot tidak
  dapat menghapus berkas.
- **Verifikasi:** QA visual lokal mesin P.A (Chrome
  headless, data cadangan SD 316): overview compact +
  pita kelompok, filter kelompok menyaring (REFERENSI /
  MASTER → 7 baris), pencarian menyaring ("profil" →
  1 baris), klik baris membuka detail utuh. Tes
  SyncedDataSpjEntities + SyncedDataThemePrimitiveUi
  lulus; Pint, `git diff --check`, `npm run build`,
  theme:qa, density:qa lulus. Satu kegagalan lama pada
  GuiAudit09To13SourceReadinessTest (assert string CSS
  lantai sentuh 2.75rem yang sudah dicabut commit
  82bff47) sudah ada di basis 3848876 dan tidak terkait
  perubahan ini.
- Sesudah push: di mesin pengguna cukup `git pull` +
  `npm run build` (tanpa migrasi); `git rm
  resources/views/synced-data/partials/navigation.blade.php`
  opsional.

## Performance: perbaikan temuan teratas audit 2026-11-29 (N+1 resolver, snapshot, cache dashboard, logo)

- **Permintaan Wilda (2026-11-29):** "Perbaiki temuan
  teratas" dari audit performance (aplikasi mulai
  terasa lelet). Laporan audit + data mentah disimpan
  di luar repo oleh P.A; angka di bawah diukur ulang
  dengan metode audit yang sama di QA lokal (data
  cadangan SD 316, konteks 2026 · BOS Reguler).
- **Temuan 1 — N+1 resolver mirror:** pemeriksaan
  `Schema::hasTable/hasColumn` kini dimemo per request
  di `ArkasMirrorResolver` (singleton; dibersihkan
  `forget()`) dan payload `arkas_mirror_ref_kode`
  dimuat sekali per request menjadi indeks memori
  (per ID_REF_KODE dan per kode+tahun), bukan per
  baris daftar. `ArkasActivityHierarchyResolver`
  mendelegasikan pencarian referensi ke resolver.
  Kolom `sx_*` ternyata ADA di DB pusat QA
  (`PRAGMA table_info` menyembunyikan generated
  columns — sumber kesimpulan audit yang keliru);
  migrasi repair idempoten
  `2026_11_29_000001_repair_arkas_mirror_ref_kode_generated_columns`
  tetap ditambahkan sebagai pengaman untuk DB yang
  dibuat di luar jalur migrasi (guard hasTable/
  hasColumn + cek indeks; no-op bila sudah lengkap).
- **Temuan 2 — snapshot payload penuh:** payload
  rapbs ter-decode pada pass pertama `snapshot()`
  dipakai ulang oleh pass identitas (muatan kedua
  penuh atas tabel yang sama hilang); pemeriksaan
  skema di `ArkasMirrorBudgetService` dimemo per
  request. Memo lintas panggilan untuk record
  anggaran **sengaja dicabut** sesudah terbukti
  memutus kesegaran `latestRevisionId()` (revisi lama
  terbaca sesudah sinkronisasi dalam lifetime
  container yang sama — tertangkap
  RpdPlanValidationTest); tabel anggaran kecil (satu
  baris per revisi) dan hasil `snapshot()` sudah
  dimemo `$snapshotCache` per kunci dana|tahun|revisi.
  Semantik snapshot tidak berubah (revisi terakhir
  LAST_UPDATE + is_delete = 0).
- **Temuan 3 — agregat dashboard:** agregat skalar
  dashboard (statistik, hitungan rekonsiliasi/paket/
  perhatian, ringkasan triwulan) di-cache 60 detik
  per sekolah+tahun+sumber dana mengikuti pola cache
  header yang sudah ada; antrean kerja, draf pertama,
  dan sinkron terakhir tetap live. Konsekuensi: angka
  agregat bisa basi maks. 60 detik.
- **Temuan 4 — logo:** `logo-app-spj.png` 614×614
  312 KB → 256×256 palet 12,5 KB (tampilan terbesar
  7,5rem); aset per halaman 952 → 652 KB.
- **Angka sebelum → sesudah (QA lokal, median 5×):**
  /transaksi 806 → 271 query; /spj 213 → 112;
  penganggaran-rkas 91 → 79; dashboard 72 → 66
  (cache hangat); RPD detail 58 → 57. DupMax
  /transaksi masih 73 — satu query lain berulang per
  baris di luar cakupan perbaikan ini (kandidat
  lanjutan). Milidetik QA lokal tidak mewakili Herd
  pengguna; pola query yang representatif.
- **Verifikasi:** ArkasMirrorSourceValue 11,
  DashboardMetrics 5, MirrorPeriodScope 2,
  ArkasFixedMirror 3, ArkasFixedMirrorPrune 3,
  ArkasMirrorHealth 2, ArkasMirrorIntegrity 4,
  RkasBudgetFilter 6, RpdDisbursement 18,
  RpdPlanValidation 4, RpdBosReport 17,
  RpdRevisionFreshnessRepro 8 — semua lulus; Pint,
  `git diff --check`, `npm run build` lulus; migrasi
  repair teruji no-op di QA. Review dampak
  dokumentasi: kontrak/output tidak berubah, tidak
  ada dokumen lain yang perlu diubah.
- **Sesudah push di mesin pengguna:** `git pull` +
  `php artisan migrate` (migrasi repair sx_*) +
  `npm run build`. Rekomendasi deploy (bukan kode):
  `php artisan config:cache` + `route:cache` sesudah
  pull (ulangi bila `.env` berubah; `route:clear`
  bila route berubah). Sinkron ARKAS async tetap
  rekomendasi saja — default tidak dibalik karena
  ketersediaan queue worker di Herd belum terbukti.

## RPD: isian kebutuhan berpola ribuan + tombol Cetak Tabel Rencana Belanja (2026-11-29)

- **Permintaan Wilda (2026-11-29):** (1) "Nilai RKAS
  perbulan jadikan pattern ribuan pada panel kepala
  Dokumen"; (2) "Tambahkan tombol cetak di sebelah tombol
  tambah isinya tabel rencana belanja lengkap seperti yang
  ditampilkan pada halaman ini, berikut kategorinya dalam
  buat dalam excel dan print html".
- **Pola ribuan:** isian `need_month_1..3` pada panel Kepala
  Dokumen menjadi teks `inputmode="numeric"` rata kanan
  monospace dengan pemisah ribuan (`1.000.000`), mengikuti
  pola `accounting()`/`parseAccounting()` halaman SPJ
  (`Intl.NumberFormat` id-ID). Skrip halaman memformat saat
  mengetik (karet dipertahankan) dan melepas pemisah saat
  kirim; `updateHeader` menormalisasi ulang di server
  sebelum validasi, jadi nilai tersimpan selalu angka murni
  dan angka tanpa pemisah tetap diterima.
- **Tombol Cetak:** dropdown `x-ui.action-menu` berlabel
  "Cetak" di sebelah tombol Tambah pada Tabel Rencana
  Belanja, berisi "Print (HTML)" dan "Excel". Keluaran baru
  terpisah dari Cetak Format Dinas/Softcopy Dinas (tidak
  diubah): cetak HTML (`GET rencana/cetak`, tampilan
  `print-plans`) dan Excel satu sheet "Rencana Belanja"
  (`GET rencana/excel`,
  `RpdDisbursementExcelService::exportPlans()`) — keduanya
  memuat tabel persis halaman kerja: kelompok kategori
  1.1–1.8 + subtotal, baris rencana + keterangan sebaris,
  rincian item (kode rekening, kategori, harga satuan, jlh
  rencana, total), urutan `sort_order`, ringkasan RKAS
  Triwulan/Total/Sisa/Tunai-Non Tunai, dan kop surat
  Pengaturan Sekolah (data-URI pada cetak; gambar baris 1
  pada Excel). Subtotal/total Excel berupa rumus; nomor
  kategori tipe teks.
- **Verifikasi:** 3 tes baru pada `RpdDisbursementTest`
  (nilai ribuan tampil + tersimpan murni termasuk 0 dan
  nilai besar; cetak HTML memuat kategori/subtotal/rincian;
  Excel memuat kelompok/rincian/rumus/kop) — hasil suite
  dan QA visual dicatat pada laporan pengerjaan. Sesudah
  `git pull` di mesin pengguna cukup `npm run build` (tanpa
  migrasi). Belum di-commit/push saat entri ini ditulis —
  menunggu pemeriksaan overlap + persetujuan Wilda.

## Merge: pemulihan perubahan AMWAL yang tertimpa push snapshot (2026-11-29)

- **Kejadian:** push snapshot fitur validasi RPD + kop surat (P.A) berbasis `a860792` menimpa 4 commit AMWAL yang sudah lebih dulu ada di `origin/main` (`f65a2c9` centang pemilih mengisi Jlh Rencana, `ef20fdc` Kepala Dokumen panel lipat, `0c615d7` seret-urutan baris + nomor Excel teks + toast, `b3f7a68` keterangan sejajar judul + tombol Rincian). Berkas tertimpa: `RpdDisbursementController`, `RpdDisbursementService`, `RpdDisbursementExcelService`, `rpd/show.blade.php`, `RpdDisbursementTest`, dan berkas ini.
- **Pemulihan:** merge `b3f7a68` ke commit validasi P.A (`e986970`). Konflik di 3 berkas diselesaikan dengan mempertahankan kedua fitur: use statements Excel digabung (`DataType` + kop surat), judul Tabel Rencana Belanja membawa badge validasi + petunjuk seret, baris rencana `baris-rencana py-1` + `data-rencana-id` (pegangan seret + tombol Rincian AMWAL berdampingan dengan icon validasi P.A), skrip validasi dan skrip seret/Rincian sama-sama dipertahankan, entri progres kedua pihak dipertahankan kronologis. Controller/Service/Test ter-merge otomatis dan diverifikasi memuat `reorderPlans` + `validatePlanItems` sekaligus.

## Validasi item RPD vs ARKAS + kop surat pada cetak/Excel RPD (2026-11-29)

- **Permintaan Wilda (2026-11-29):** "tambahkan fitur validasi
  pada halaman ini jika item barang yang ada di rpd rencana
  belanja pada halaman ini berbeda dengan item rencana di
  arkas" (halaman detail RPD Pengajuan); desain compact:
  "jangan menambah baris baru, kalau ada informasi validasi
  buatkan dalam bentuk icon button yang menampilkan modal";
  baris rencana `baris-rencana py-3` → `py-1`; "warna yang
  berbeda pada kategori belanja (warna kategori tetap sama
  (sedikit dark) supaya berbeda dengan isi belanjanya)";
  "tambahkan juga kop surat pada cetak format dan excel. kop
  surat sudah ada di pengaturan".
- **Penerapan validasi:** `RpdDisbursementService::
  validatePlanItems()` membandingkan snapshot `rpd_items`
  dengan revisi ARKAS terakhir (`latestRevisionId()`), live
  saat halaman dibuka. Kunci pencocokan: ID_RAPBS persis →
  identitas kode rekening + uraian → uraian saja (ID_RAPBS
  berganti per revisi — terbukti pada data cadangan: Raket
  Badminton 10 ID berbeda pada 10 revisi); baris kembar
  dipilih yang paling sedikit perbedaannya. Perbedaan:
  item tidak ditemukan, kode rekening berubah, harga satuan
  berubah, rencana ARKAS berubah (volume/jumlah), jumlah
  rencana melebihi rencana ARKAS terbaru. Tampilan: badge
  kecil pada judul Tabel Rencana Belanja + icon button
  peringatan pada baris rencana dan sel item (modal rincian
  jenis + nilai rencana vs ARKAS, pola modal halaman yang
  sama); hanya peringatan, tidak memblokir simpan/cetak.
  Judul kelompok kategori 1.1–1.8 berlatar
  `--ui-surface-soft`; baris rencana `baris-rencana py-1`.
- **Penerapan kop surat:** cetak menampilkan gambar kop dari
  pengaturan (`letterhead_path`, data-URI pola
  `SpjPdfService`) di atas judul; Excel menanam gambar kop
  selebar A:H pada baris 1 (pola
  `SpjTemplateService::fillExcelLetterhead`) dan seluruh isi
  + rumus bergeser satu baris. Tanpa kop terunggah, keluaran
  persis seperti sebelumnya; cetakan lain tidak berubah.
- **Verifikasi:** `RpdPlanValidationTest` baru 4 tes/51
  assertions; `RpdDisbursementTest` +2 tes kop (cetak
  menampilkan kop; Excel 1 drawing + baris/rumus bergeser);
  regresi `RpdDisbursementTest` + `RpdPlanValidationTest` +
  `RpdBosReportTest` + `RpdRevisionFreshnessReproTest` 43
  tes/422 assertions lulus; Pint lulus; `git diff --check`
  bersih; `npm run build` sukses. QA visual lokal (Chrome
  headless, data cadangan SD 316): keadaan bersih tanpa
  penanda, keadaan berbeda (badge + icon button), modal
  terbuka berisi rincian, cetak berkop — tangkapan di
  `~/workspace/qa-rpd-validasi/`; DB QA dipulihkan sesudahnya.
- Perbedaan dokumentasi-vs-aplikasi yang ditemukan saat
  pencocokan dan ditutup: `PERIODIC_REPORT_MODULE.md`
  menyebut "Item hanya dapat dipilih bila tersedia > 0",
  padahal pemilih menampilkan item habis paling belakang
  (tidak dapat dipilih) — redaksi diselaraskan. Entri
  CURRENT_PROGRESS 2026-11-29 sebelumnya mencatat pekerjaan
  a860792 "belum di-commit/push saat entri ini ditulis" —
  kini sudah ter-push (a860792 adalah HEAD).
- Sesudah `git pull` di mesin pengguna cukup `npm run build`
  (tanpa migrasi). Belum di-commit/push saat entri ini ditulis
  — menunggu persetujuan Wilda.

## RPD: keterangan baris sejajar judul + tombol Rincian di samping pegangan seret (2026-11-29)

- **Permintaan AMWAL:** (1) keterangan baris rencana ("10 item anggaran · Non Tunai · PT. Maju Bersama Madina (SIPLah)") dipindah sejajar dengan judul baris ("1. Pembelian ATK"); (2) pengciut "Rincian item anggaran" dijadikan tombol yang ditempatkan di samping pegangan seret.
- **Perubahan (`rpd/show.blade.php` saja):** baris judul kini satu baris visual — nomor urut + rincian belanja + keterangan (jumlah item, cara bayar, penerima, nomor rekening) sebagai teks kecil redup sesudah judul, membungkus wajar di layar sempit. Lipatan `<details>/<summary>` diganti tombol **Rincian** (gaya `ui-btn ui-btn-secondary` kecil, `aria-expanded`, panah berputar) yang duduk tepat sesudah pegangan ⠿ dan sebelum judul; panel rincian menjadi `<div class="panel-rincian hidden">` yang dibuka/ditutup pendengar klik delegasi `.tombol-rincian`. Isi tabel rincian tidak berubah; perilaku seret tidak terpengaruh (baris hanya draggable lewat pegangan).
- **QA:** Playwright lokal 10/10 (teks judul+keterangan satu baris; urutan kendali seret → Rincian → judul; panel tertutup di awal, terbuka/tertutup lewat tombol, `<details>` lama hilang). Tes `RpdDisbursementTest` 13/199 lulus termasuk assertion `tombol-rincian`/`panel-rincian`; `git diff --check` bersih.

## RPD: urutan baris bisa diseret, nomor Excel tipe teks, notifikasi toast (2026-11-29)

- **Permintaan AMWAL:** (1) setiap baris Rencana Belanja pada halaman dokumen RPD bisa diurutkan ulang dengan seret & letakkan (mis. "Pembelian ATK" dari nomor 1 menjadi nomor 2 di grup Persediaan), tersimpan, dan terbawa ke Excel; (2) kolom nomor berkode titik (1.1, 1.2, dst) di Excel menjadi tipe teks agar tidak berubah menjadi angka koma; (3) notifikasi berhasil/galat menjadi toast.
- **Urutan (tanpa migrasi — kolom `rpd_plans.sort_order` sudah ada dan `recap()` sudah mengurutkan berdasarkannya):** `RpdDisbursementService::reorderPlans()` menukar pemilik slot sort_order di dalam satu grup kategori (grup lain tidak tersentuh; daftar id yang tidak cocok persis dengan isi grup ditolak `InvalidArgumentException`). Endpoint baru `POST /laporan-periode/rpd-pencairan/{id}/rencana/urutan` (`spj.periodic-reports.rpd.plan-reorder`, JSON, tercatat di audit `reorder_plans`). Halaman dokumen: tiap baris rencana kini bernomor urut dalam grupnya dan berpegangan seret ⠿ (baris hanya draggable lewat pegangan agar klik Ubah/Hapus/lipatan rincian tidak terganggu); seret dibatasi di dalam grupnya; sesudah letakkan, urutan DOM dikirim ke endpoint dan nomor urut diperbarui setempat. Karena cetak dinas dan Excel membaca `recap()`, urutan baru terbawa ke keduanya.
- **Excel:** sel kolom A berkode titik — nomor kategori `1.1`–`1.8`, nomor rekap `1.9`–`1.16`, dan `1.17`/`1.18` — kini ditulis `setCellValueExplicit(..., DataType::TYPE_STRING)` di `RpdDisbursementExcelService` agar Excel menampilkannya persis sebagai teks, bukan 1,1.
- **Toast:** ketiga halaman RPD (index, dokumen, form rencana) kini memuat `tabel-form.css` + `@include('tabel-form::modal_konfirmasi')` (pola yang sama dengan halaman Sub Kertas Kerja), sehingga flash berhasil/galat ter-render sebagai toast teranimasi dan `window.tampilToast()` tersedia; simpan urutan melaporkan hasilnya lewat toast sukses "Urutan rencana belanja tersimpan." atau toast galat (halaman dimuat ulang sesudah jeda agar tampilan kembali sama dengan server).
- **QA:** tes baru `test_reorder_plans_within_category_persists_and_flows_to_outputs` (penolakan daftar tak lengkap 422; urutan tertukar menetap; halaman dokumen + cetak + Excel mengikuti; tipe data sel 1.1 dan 1.17 = string). Playwright lokal 9/9: seret baris B ke atas A mengubah DOM + nomor, payload `{kategori, urutan}` benar, toast sukses tampil, dan toast galat tampil saat server menolak. Suite RPD 13/197 lulus, Pint lulus, `git diff --check` bersih.

## Kepala Dokumen RPD menjadi panel lipat (2026-11-29)

- **Permintaan AMWAL:** panel Kepala Dokumen pada halaman dokumen RPD Pengajuan Pencairan dijadikan panel lipat.
- **Perubahan:** section Kepala Dokumen tulisan tangan di `rpd/show.blade.php` diganti komponen baku `x-ui.form-section` dengan `collapsible` dan `panel-id="kepala-dokumen-rpd"` (mengikuti aturan GUI: pakai ulang primitive `x-ui.*`). Panel **terlipat secara bawaan** dan **otomatis terbuka bila sesi membawa galat validasi** (`:open="session()->has('errors')"` — sengaja bukan `$errors->any()` agar halaman tetap ter-render pada konteks tanpa middleware berbagi galat). Tombol "Segarkan Kebutuhan dari ARKAS" pindah ke slot `actions` sehingga tetap terlihat walau panel terlipat; seluruh isian kepala (label triwulan, kebutuhan per bulan, tempat & tanggal tanda tangan, tombol Simpan Kepala Dokumen) tidak berubah nama maupun perilakunya.
- **QA:** Playwright lokal pada dump halaman dokumen — 9/9 lulus (panel ada dan terlipat di awal, tombol "Buka panel" membuka isian termasuk Label Triwulan, klik lagi melipat, tombol Segarkan tetap terlihat). Tes `RpdDisbursementTest` 12/173 lulus termasuk assertion id panel + `aria-controls`; `git diff --check` bersih.

## Pemilih RPD: centang mengisi Jlh Rencana sebesar sisa (2026-11-29)

- **Permintaan AMWAL:** (1) ketika checkbox item pada pemilih RPD dicentang, Jlh Rencana terisi otomatis sebesar sisa; (2) ketika centang dilepas, jumlah rencana kembali 0.
- **Perubahan (JS saja, tanpa perubahan server):** pendengar `change` pada `.kotak-pilih-item` di `rpd/show.blade.php` (modal pemilih utama) dan pendengar delegasi `.kotak-tambah` di `rpd/plan-form.blade.php` (modal Tambah Item pada form rencana) kini: saat dicentang mengisi isian volume dengan `data-sisa-item` (item berharga satuan) atau isian jumlah dengan sisa rupiah `data-sisa`/`data-sisa-rp` (item tanpa harga satuan); saat dilepas mengembalikan isian ke 0 (perilaku lepas-centang ini sudah ada sebelumnya). Baris modal yang dibangun ulang lewat `buatBarisTambah()` ikut berperilaku sama karena membawa data-sisa yang sama. Hitung total tetap lewat `segarkanTotal()`/`segarkanJumlah()` yang ada; sinkronisasi centang dari ketikan manual tidak diubah.
- **QA:** Playwright lokal pada dump halaman dokumen + halaman ubah rencana — 9/9 lulus (centang Buku terisi 40 dan total Rp 2.000.000; lepas centang kembali 0; centang Listrik tanpa harga satuan terisi sisa rupiah 300.000; perilaku sama pada modal tambah). Tes `RpdDisbursementTest` 12/171 lulus termasuk assertion baru penanda skrip perilaku pada halaman dokumen; `git diff --check` bersih.

## RPD Pengajuan membaca revisi terakhir menurut LAST_UPDATE + sinkron kanonis me-mirror anggaran (2026-11-29)

- **Laporan Wilda (2026-11-29):** qty item diubah di ARKAS (raket
  6 → 4) dan sudah sinkron, tetapi pemilih item RPD Pengajuan
  masih membaca qty lama. Diagnosis: (1) sinkron kanonis
  ("Sinkron Semua ARKAS") tidak pernah menulis
  `arkas_mirror_anggaran` sehingga revisi baru tidak terdaftar;
  (2) pemilihan revisi memakai urutan aktif/approve sebelum
  `LAST_UPDATE`; (3) RPD hanya membaca revisi yang sudah disahkan.
- **Keputusan Wilda (2026-11-29):** "cukup tanggal last_update dan
  is_delete = 0, tidak mesti harus pengesahan. karena beberapa
  item hanya salah nomor rekening dan masih berjenis belanja yang
  sama, longgarkan aturannya"; "perbaiki sinkron sidebar menjadi
  lebih lengkap"; "hapus saja aturan desain nomor 3 yang hanya
  membaca RPD yang sudah disahkan".
- **Penerapan:** `ArkasMirrorBudgetService` mendapat
  `latestRevisionId()` (revisi terakhir: `is_delete = 0` →
  `LAST_UPDATE` desc → `CREATE_DATE` desc, tanpa syarat
  aktif/pengesahan); `latestAnggaranIds()` mengikuti definisi
  yang sama; `revisions()`/`revisionModes()` tidak berubah (flag
  tetap info tampilan tab). `RpdDisbursementService::budgetRows()`
  dan basis `RkasBudgetSimulator` memakai `latestRevisionId()`.
  `ArkasSynchronizationServiceV2::synchronize()` kini memuat baris
  `anggaran` (`loadAnggaran`, pola `loadRkasPeriods`: kegagalan
  fetch hanya dicatat, sinkron utama tetap jalan) dan meng-upsert
  ke `arkas_mirror_anggaran` per `id_anggaran` (`saveAnggaran`,
  pola `ArkasFixedMirrorService`); hasil sinkron menambah kunci
  `anggaran`. Konsumen yang tetap approved-only (tidak diubah):
  laporan berkala resmi `SpjPeriodicReportPrintService`, audit
  antar-pengesahan `ArkasMirrorAuditService`, tab bawaan
  Penganggaran RKAS, dan `RkasReportService` (revisi pilihan
  pengguna).
- **Verifikasi:** uji reproduksi baru
  `RpdRevisionFreshnessReproTest` (8 uji: revisi belum disahkan
  dengan `LAST_UPDATE` terbaru terbaca 4; revisi `soft_delete = 1`
  tidak terbaca; sinkron kanonis mengisi mirror anggaran;
  kegagalan fetch tidak menggagalkan sinkron) lulus; regresi
  `RpdDisbursementTest` + `RpdBosReportTest` +
  `SafeArkasSynchronizationTest` + `ArkasFixedMirrorTest` +
  `ArkasFixedMirrorPruneTest` + `RkasRevisionModesTest` (55 uji)
  dan konsumen snapshot (45 uji) lulus; Pint lulus; QA visual
  halaman RPD Pengajuan + pemilih item di QA lokal normal
  (64 kandidat TW III 2026 pada data cadangan SD 316).
- Sesudah `git pull` di mesin pengguna cukup `npm run build`
  (tanpa migrasi). Belum di-commit/push saat entri ini ditulis —
  menunggu persetujuan Wilda.

## Desain ulang halaman login: split screen + kartu kaca (2026-11-29)

- **Keputusan Wilda (2026-11-29):** halaman `/masuk` memakai desain acuan
  gabungan varian 2 (split screen) dan 3 (kaca gelap): panel ilustrasi
  kiri bergradasi, kartu login kaca buram kanan, pengalih tema kanan atas.
- **Penerapan (3 berkas):** `auth-login-standardization.css` ditulis ulang
  berbasis token (panel gradasi aksen/sidebar, kartu
  `color-mix(--ui-surface-base 78%)` + `backdrop-filter: blur(20px)
  saturate(1.5)`, tombol solid `--theme-action-bg` sebagai pengecualian
  ter-scope dari penyatuan aksen-wash, kontrol tema pindah kanan atas
  khusus halaman login via `body:has(main.auth-login-page)`); markup panel
  visual + ilustrasi SVG inline (gedung sekolah, buku, kalkulator) di
  layout `public-tailwind.blade.php` hanya untuk halaman login; judul
  login menjadi "Selamat Datang di SPJ BOSP" + `data-page-header-raw`
  agar normalizer page-header tidak menempelkan hero mesh. Warna 29
  profil tema dipertahankan; mode terang memakai permukaan terang dengan
  struktur sama; kunci putih input mode gelap dihapus (input mengikuti
  token komponen). Tanpa aset eksternal; logika autentikasi, CSRF,
  pesan galat, dan tautan tidak berubah.
- **Catatan teknis:** jangan menulis `-webkit-backdrop-filter` bersamaan
  dengan properti standar — minifier membuang yang standar dan Chrome
  mengabaikan bentuk berawalan saja (terverifikasi QA lokal); jangan
  menulis pola `*/` (mis. `--ui-*/`) di dalam komentar CSS — menutup
  komentar lebih awal dan menggugurkan sisa berkas.
- **Verifikasi QA lokal (mesin P.A, Chrome headless):** tangkapan
  sebelum/sesudah desktop + mobile pada tema Light Modern, ARKAS Light,
  ARKAS Dark V2, Apple Dark; login akun QA berhasil ke Pilih Sekolah;
  kata sandi salah menampilkan galat dengan benar; toggle tema bekerja;
  Pilih Sekolah tidak berubah. `npm run build` sukses (435,98 kB),
  `theme:qa` + `density:qa` lulus, `git diff --check` bersih.
- Sesudah `git pull` di mesin pengguna cukup `npm run build` (tanpa
  migrasi). Belum di-commit/push saat entri ini ditulis — menunggu
  persetujuan Wilda sesudah melihat tangkapan.

## Penjaga NPSN pada sinkronisasi mirror ARKAS (2026-11-28)

- **Permintaan AMWAL:** bila NPSN sekolah lokal berbeda dengan NPSN pada database sumber ARKAS, penarikan data harus GAGAL dan memberi pemberitahuan — mencegah terulangnya kontaminasi mirror oleh path sekolah lain.
- **Penjaga baru `ArkasFixedMirrorService::assertSourceSchoolMatches()`:** dipanggil di awal `syncSchool()` dan `syncCentral()` (dengan demikian juga `syncAll()` serta semua jalur UI, antrean, dan CLI yang melewatinya). Penjaga membaca identitas sumber lewat perintah bridge `identity` lalu membandingkan `NPSN` dengan NPSN sekolah pemilik sumber. Bila sumber tidak terhubung ke sekolah, NPSN tidak terbaca, atau berbeda, sinkronisasi melempar `RuntimeException` SEBELUM satu baris pun ditarik: "Sinkronisasi dibatalkan: NPSN database ARKAS (X) tidak sama dengan NPSN sekolah ... (Y). Periksa kembali path sumber ARKAS — kemungkinan tertukar dengan database sekolah lain." Pesan itu tampil sebagai status GAGAL beserta pesannya pada halaman Pusat Sinkronisasi (jalur antrean) dan sebagai flash galat (jalur langsung).
- Sinkronisasi utama V2 (`ArkasSynchronizationServiceV2`) sudah memiliki penjaga setara; perubahan ini menutup celah pada lajur mirror yang sebelumnya tidak memeriksanya.
- Tes: `ArkasFixedMirrorPruneTest` ditambah kasus NPSN berbeda (sumber SDN 316 pada sekolah SDN 318) — sinkronisasi melempar galat berisi kedua NPSN dan isi mirror tidak berubah; regresi terkait 47 tes/249 assertions + 6 tes/147 assertions lulus, Pint lulus.

Pemulihan data mirror terkontaminasi path sekolah lain (2026-11-28):
kasus nyata SDN 318 Bangun Saroha — operator sempat sinkron dari path
database ARKAS sekolah lain, lalu path dibetulkan dan sinkron diulang,
tetapi halaman Penganggaran tetap menampilkan angka sekolah lain
(total Rp 216.000.000, revisi Pengesahan ke-3/ke-4) di atas data
sekolah sendiri (Rp 120.600.000, ke-1/ke-2). Dua akar masalah:
(1) sinkron mirror lajur sekolah `ArkasFixedMirrorService` hanya
upsert — baris sekolah asing (anggaran, rapbs, kas_umum, dst.) tidak
pernah terhapus dan revisi anggaran asing yang lebih baru memenangi
pemilihan snapshot `ArkasMirrorBudgetService`; (2) form sidebar
"Sinkron Semua ARKAS" di layout kehilangan kutip penutup atribut
`action` sehingga sinkron utama selalu 404
(`/sinkronisasi/arkas%20class=`). Perbaikan: `syncTable` lajur
sekolah kini memangkas baris basi sesudah upsert (fetch tabel penuh;
fetch kosong tidak pernah memangkas), `syncKasUmumEnriched`
memangkas gabungan semua tahun hanya bila seluruh tahun terbaca;
statistik `pruned` mengalir ke ringkasan, pesan job, dan audit;
form sidebar diperbaiki. Sesudah `git pull`, pemulihan sekolah yang
terlanjur terkontaminasi cukup: betulkan path sumber, jalankan
"Sinkronisasi Sekolah Aktif" sekali — baris asing terhapus dan
Penganggaran kembali ke revisi sah sekolah sendiri. Tes:
ArkasFixedMirrorPruneTest 2 lulus (prune 3 tabel + penjaga fetch
kosong), regresi terkait 54 lulus, ArkasFixedMirrorTest 3 lulus
(termasuk penjaga kutip action form sinkron).

Koreksi render tinggi kontrol tepat 35px (2026-11-28, belum commit): ukur ulang browser pengguna sesudah 82bff47 di halaman Pilih Sekolah (tema ARKAS Light) menunjukkan kolom pencarian utama, tombol "Pilih →", dan trigger pemilih tema masih ±37–38px, kolom "Cari opsi" + item option panel tema ±40px (tidak berubah), dan tombol bulat "Keluar" ±39px. Verifikasi dari CSS keluaran: tidak ada aturan pesaing — tiap elemen hanya punya satu aturan tinggi dan token hanya bernilai 35px; penyebabnya `min-height` hanya lantai, sedangkan konten kontrol (line-height warisan 1.5 + padding rem) berada hanya 0,2–2,6px di bawah lantai 35px sehingga mudah melampauinya mengikuti metrik font/ukuran root browser; dua penyimpangan nyata dari kode: tombol Keluar memakai `!min-h-9` (36px) di Blade dan `.context-dropdown-option` berpadding vertikal .65rem tanpa min-height (±42px). Perbaikan: kontrol satu baris kini memakai `height` tetap setara token + `line-height: 1.25rem` eksplisit (`box-sizing: border-box` global dari preflight) — `.ui-input`/`.select`/`.ui-select` (+ modifier `.select-xs/sm/lg/xl` diberi height sepadan agar semantik ukurannya utuh), `.ui-searchable-select-trigger`, `.ui-searchable-select-search`, `.ui-searchable-select-option` di `token-native-components.css`, serta `.context-dropdown-trigger` dan `.context-dropdown-option` (padding vertikal .65rem → .45rem selaras pola searchable option) di `public-context-standardization.css`; `.ui-btn` memakai `max-height` setara token (bukan `height`) agar tombol kompak dalam tabel data (`!min-h-0`) tetap lebih pendek dari 35px; tombol Keluar di `public-tailwind.blade.php` diganti ke `!min-h-[var(--profile-control-height)] !w-[var(--profile-control-height)]` (diameter tepat 35px). Tidak diubah: chip/lencana label, baris data, kartu, textarea, tombol kompak dalam tabel data, tiga lapisan dilindungi, warna tema. Evidence lokal: `npm run build` sukses (CSS 481,53 kB), `theme:qa` + `density:qa` lulus, aturan pemenang terverifikasi di CSS keluaran (height + line-height pada tiap selektor target, token hanya 35px). Status RVR: menunggu ukur ulang browser pengguna.

Tinggi kontrol seragam 35px (2026-11-28, belum commit): atas keputusan pengguna sesudah pengukuran browser di halaman Pilih Sekolah (kontrol Rekon terukur 40–45px, lebih tinggi dari PBJ-REVIT ±33–38px; pengguna: "jadikan saja 35px"), token `--profile-control-height` dan `--profile-form-control-height` menjadi **35px** di `theme-profiles.css` untuk `:root` dan semua varian density (dense/compact/comfortable/spacious) — density kini hanya mengatur gap/padding header/konten/form/tabel, tidak lagi tinggi kontrol. Literal tinggi kontrol diarahkan ke token: tombol `main button`/`.btn`/`.ui-btn` di `human-ui.css` (termasuk aturan ≤640px yang sebelumnya 2.75rem), lantai sentuh `max(token, 2.75rem)` pada `[data-package-tab]` di `spj-workspace-standardization.css` dicabut, `.spj-work-queue-item`, `.ui-tab`, `.ui-action-menu-item`, tombol paginasi (`ui-generalization.css` + `table-standardization.css`), `.transaction-action-button` + tombol nav paginasi (`transaction-list-actions.css`), kontrol `.spj-builder-form` (`transaction-detail-normalization.css`), `.ui-btn` footer fieldset rincian (`transactions-standardization.css`), `.dashboard-priority-action`, input/tombol login (`auth-login-standardization.css`, sebelumnya 3.35rem/3.2rem), `.db-search input` + `.tm-tab` (`settings-database-standardization.css`), `.public-theme-toggle`/`.public-theme-select` dan `.context-dropdown-trigger` (`public-context-standardization.css`), `.ui-searchable-select-search` + `.ui-searchable-select-option` (`token-native-components.css`); fallback `var(--profile-control-height, 2.75rem)` diperbarui ke 35px. Padding vertikal kontrol disetel agar render = 35px (`.ui-btn` .4rem; `.ui-input`/`.ui-select`/trigger .35rem; legacy form `forms-standardization.css` .35rem; `.btn`/`.form-control` `app-base.css` .25rem; trigger konteks .25rem; pencarian dropdown .25rem; input login .25rem; aksi dashboard .25rem; pencarian database .25rem; antrean kerja SPJ .25rem). Kolom pencarian utama Pilih Sekolah (`x-ui.input.context-search`) mengikuti token lewat `.ui-input`. Tidak diubah: tiga lapisan dilindungi (`header-button-unification.css` masih memaksa 2.2rem pada tombol header), `.app-nav` sidebar 2.65rem, tombol/input kompak di dalam tabel data (2rem/1.75rem/1.9rem — mengubahnya menggeser tinggi baris data), `.ui-choice-card`, modifier ukuran `.select-xs/sm/lg/xl`, textarea, kartu/baris data/header. Evidence lokal: `npm run build` sukses (CSS 480,87 kB), `theme:qa` + `density:qa` lulus, token di CSS keluaran hanya bernilai 35px (5 kemunculan). Status RVR: menunggu uji browser pengguna.

Koreksi lebar panel dropdown (2026-11-28, belum commit): atas temuan uji browser pengguna pada pemilih tema halaman Pilih Sekolah (panel daftar membentang ±100% lebar viewport, 11–12× lebar trigger), formula lebar `.ui-daisy-select-menu-portal` diganti dari `min-width: min(max-content, calc(100vw - 2rem))` (max-content isi panel sangat besar sehingga panel selalu selebar viewport) menjadi batas wajar: lebar dasar = lebar trigger (width inline dari JS), `min-width: min(16rem, calc(100vw - 2rem))` (label tema terpanjang "Fuchsia Expressive" butuh ±12rem pada `--ui-font-caption` termasuk ikon centang dan padding) dan `max-width: min(24rem, calc(100vw - 2rem))` agar panel tidak pernah fullwidth; label yang melebihi lebar panel tetap satu baris terpotong elipsis. Panel non-portal komponen Blade (`.ui-searchable-select-menu`, `left: 0; right: 0`) selalu selebar wrapper/trigger dan tidak memakai formula max-content (diperiksa, tidak diubah). Radius panel (kartu 1rem), item option (.75rem satu baris), trigger pil 999px, dan clamp JS `positionMenu()` tidak diubah — clamp tetap mengukur lebar aktual panel sesudah width inline dipasang, kini dengan lebar yang sudah dibatasi CSS. Warna tema dan tiga lapisan yang dilindungi tidak disentuh. Status RVR: menunggu uji browser pengguna.

Koreksi radius panel daftar dropdown (2026-11-28, belum commit): atas temuan uji browser pengguna pada pemilih tema halaman Pilih Sekolah (panel daftar terbuka berbentuk oval raksasa karena radius pil 999px terpasang pada panel, memotong awal label dan terpotong di bawah), panel daftar dropdown kini memakai radius kartu `var(--profile-card-radius)` 1rem — `.ui-searchable-select-menu` (termasuk menu portal enhancer `daisy-select-dropdown.js`, pemilih tema publik `#public-theme-select` dan terautentikasi `#theme-select`) dan `.context-dropdown-menu` pemilih tahun; panel menu menjadi kolom flex agar area opsi menyusut dan menggulir di dalam `maxHeight` panel alih-alih terpotong overflow. Item option tetap radius sedang `.75rem` satu baris dan trigger/select tetap pil 999px (tidak diubah); warna tema dan tiga lapisan yang dilindungi tidak disentuh. Positioning horizontal portal dari JS (`positionMenu` di `daisy-select-dropdown.js`) kini menjepit `left` ke rentang `[16px, innerWidth − 16px − lebar panel aktual]`: lebar panel diukur sesudah `width` inline dipasang (panel dapat lebih lebar dari trigger karena `min-width` CSS), sehingga panel pemilih tema di pojok kanan bawah tidak lagi meluber keluar tepi kanan viewport; perilaku buka/tutup, pencarian, dan pilihan tidak diubah. Status RVR: menunggu uji browser pengguna.

Perapian CSS Tahap 0–2 (2026-11-28, belum commit): token hover
`--theme-action-hover-bg/fg` kini punya definisi global di
`theme-accessibility.css` (profil ARKAS/Apple tetap menimpa; consumer fallback
disederhanakan kecuali `view-theme-hardening.css` yang dilindungi); seluruh
definisi token `--profile-*` disatukan ke `theme-profiles.css` dari
`theme-profile-components.css`; token non-warna diseragamkan ke satu nilai
kanonik per peran (radius kontrol `.625rem`, radius kartu/header `1rem`,
tinggi kontrol `2.75rem`, skala `--ui-font-*` di `minimum-font-size.css`,
jenis huruf tunggal Instrument Sans — override SF Pro profil Apple dan `Inter`
konteks publik dihapus); nama lama (`--ui-control-*`, `--ui-radius`,
`--ui-shadow*`, `--profile-sidebar-item-radius`) menjadi alias. Warna tema
tidak diubah. Evidence lokal: `npm run build` sukses (CSS 480,41 kB dari
480,91 kB), `npm run theme:qa` + `density:qa` lulus, diff token CSS keluaran
hanya perubahan yang disengaja. Verifikasi visual browser di PC pengguna
**RVR** (belum dijalankan); PHPUnit tidak relevan (tanpa perubahan PHP).

Perbaikan 2026-11-28 (menyusul rombak RPD di bawah): kolom **Sisa pada
pemilih item RPD Pengajuan kini menampilkan sisa JUMLAH item** (volume
rencana − terealisasi − teralokasi, diturunkan dari sisa rupiah ÷ harga
satuan; item tanpa harga satuan RKAS menampilkan "—"), bukan sisa rupiah
— sesuai maksud pengguna. Batas pengisian tetap dihitung dalam rupiah
di server. `RpdDisbursementTest` 11/147 lulus + QA render lokal pemilih.

Lanjutan hari yang sama atas permintaan pengguna: **item yang sisanya
sudah 0 diurutkan paling belakang** pada pemilih, dan **validasi
maksimal rencana kini dalam jumlah item** — `stageSelection()` menolak
jlh rencana melebihi sisa item dengan pesan "sisa item" (batas rupiah
tetap sebagai pengaman); pemilih menampilkan peringatan langsung
"Melebihi sisa item (N)" di bawah isian Jlh Rencana. Tes 11/149 lulus
+ QA render lokal (urutan + peringatan terverifikasi visual).

Lanjutan hari yang sama atas permintaan pengguna: **halaman
detail/ubah rencana kini dapat diubah jumlah itemnya dan ditambah
item lagi** — tabel Item Terpilih pada form rencana (dipakai mode
susun maupun ubah) kini berisi isian Jlh Rencana/Jumlah yang dapat
diedit (dengan petunjuk Sisa per item, peringatan melebihi sisa item,
total baris + Jumlah otomatis yang hidup, dan tombol Hapus per baris),
ditambah bagian **Tambah Item Lagi** berisi kandidat di luar rencana
(centang + isi jumlah, ikut tersimpan dalam satu kali Simpan; server
tetap memvalidasi gabungannya lewat `stageSelection()`, pada mode
ubah dengan klaim rencana itu sendiri dikecualikan). Tes 12/166 lulus
+ QA render lokal halaman ubah terverifikasi visual.
Perbaikan centang (hari yang sama, laporan pengguna "checkbox tidak
bisa dipilih"): sinkronisasi centang otomatis pada pemilih modal dan
bagian Tambah Item Lagi sebelumnya berjalan pada setiap hitung ulang
termasuk saat pengguna mengeklik centang secara manual, sehingga
klik centang pada baris yang belum terisi langsung terpental lepas.
Kini centang hanya mengikuti isian saat pengguna mengetik jumlah;
klik manual tidak lagi dibatalkan hitung ulang (melepas centang tetap
mengosongkan isian barisnya). Terverifikasi Playwright lokal pada
kedua halaman: centang manual bertahan, terisi tetap tercentang,
klik ulang melepas + isian kembali 0.
Lanjutan hari yang sama atas pertanyaan pengguna: **bagian Tambah
Item Lagi kini tampil sebagai modal** — persis pola pemilih Tambah
utama di halaman dokumen (judul "Pilih Item Belanja", penjelasan
sisa, kolom yang sama, kaki berisi Total tambahan + tombol Selesai) —
bukan lagi panel lipat sehalaman. Modal tetap berada di dalam form
rencana yang sama sehingga pilihan ikut tersimpan dalam satu kali
Simpan; bagian Tambah Item Lagi di halaman kini menampilkan ringkasan
item tambahan terpilih (nama — jumlah = total) yang diperbarui
langsung. Terverifikasi Playwright lokal: modal membuka/menutup,
total tambahan dan Jumlah otomatis konsisten (Rp 1.300.000 + Buku
Rp 500.000 = Rp 1.800.000).
Lanjutan hari yang sama atas permintaan pengguna: **kedua modal
pemilih disamakan dan diberi pencarian item** — modal Tambah utama
dan modal Tambah Item Lagi kini sama-sama memiliki kotak pencarian
di bawah kepala modal (menyaring baris menurut nama barang, kode
rekening, dan kegiatan, dengan keterangan "Menampilkan X dari Y
item" dan pesan bila tidak ada yang cocok), kepala tabel lengket,
dan struktur/kaki modal yang sama. Tabel kedua modal diberi
`data-pagination="none"` agar mesin paginasi tabel global tidak
memotong daftar menjadi halaman-halaman di dalam modal — seluruh
daftar berada dalam satu area gulir modal dan pencarian menyaring
semuanya sekaligus. Tes 12/169 lulus + QA Playwright lokal pada
kedua modal (saring "buku" → 1 baris, kata tanpa hasil → pesan
kosong, hapus kata → semua baris kembali).
Rombak lanjutan hari yang sama sesuai rancangan pengguna: **item
tambahan kini bergabung ke tabel Item Terpilih** — tombol
**+ Tambah Item** berpindah ke atas tabel Item Terpilih (sebelah
kanan kepala tabel); memilih item di modal lalu klik "Masukkan ke
Tabel" memindahkan item itu menjadi baris tabel terpilih yang sama
persis seperti item utama (isian jumlah dapat diedit, ada tombol
Hapus, ikut terhitung di Jumlah otomatis dan ikut terkirim saat
Simpan). Bagian/ringkasan Tambah Item Lagi yang terpisah dihapus.
Item yang dihapus dari tabel terpilih kembali ke daftar modal
sehingga dapat dipilih lagi; isian modal memakai nama field
`pilih_tambah[]`/`volume_tambah[]`/`jumlah_tambah[]` agar tidak
pernah terkirim sebelum benar-benar dimasukkan ke tabel. Semua
pendengar JS kini memakai delegasi agar baris yang berpindah tabel
tetap berfungsi. Tes 12/170 lulus + QA Playwright lokal siklus
penuh: masukkan Buku 10 → tabel 3 baris (Rp 1.800.000), ubah ke 5 →
Rp 1.550.000, hapus Buku → Rp 1.300.000, hapus ATK (item utama) →
keduanya kembali tersedia di modal.

Penghapusan fitur 2026-11-28: **Asisten Operator DIHAPUS** atas permintaan
pengguna — halaman `/asisten` (tanya-jawab Ollama), widget asisten global
di layout, menu sidebar "Asisten", dan entri breadcrumb-nya dicabut;
`OperatorAssistantTest` kini menjadi penjaga agar rutenya tetap 404, dan
`SidebarRoleVisibilityTest` memakai hub Laporan Periode sebagai halaman
contoh sidebar (dengan konteks sekolah terikat peran). Berkas yatim yang
tidak dapat dihapus konektor GitHub dan menunggu `git rm` dari PC:
`app/Http/Controllers/AsistenController.php`,
`app/Jobs/AnswerOperatorQuestion.php`, `app/Services/OllamaClient.php`,
`app/Services/OperatorAssistantGuide.php`, `config/ollama.php`,
`resources/views/asisten/index.blade.php`,
`resources/views/components/assistant-widget.blade.php`. Sesudah
`git rm` + push dari PC tidak ada langkah lain (tidak ada migrasi/config
yang berubah di sisi aplikasi).

Fitur baru 2026-11-28: **RPD Pengajuan Pencairan** (permintaan pengguna dari
contoh format Excel dinas SDN 318 Bangun Saroha TW III 2026) — dokumen
tersimpan di hub Laporan Periode untuk menyusun pengajuan pencairan ke
dinas. Dirombak di hari yang sama mengikuti alur persis pengguna:
(1) tombol **Tambah** membuka pemilih item belanja (kolom Item Anggaran,
Kategori, Sisa, Harga Satuan, Jlh Rencana, Total) dari RPD per triwulan
yang **masih bersisa** (tersedia = rencana − realisasi BKU − alokasi
rencana lain pada tahun + sumber dana yang sama dan bulan beririsan);
(2) **Masukkan ke Rencana** membuka form item terpilih: rincian belanja
diisi manual (satu pembelian dapat menggabungkan beberapa item
anggaran), nomor VA/rekening + nama penerima manual, cara bayar
Tunai/Non Tunai, jumlah otomatis = kalkulasi item terpilih (volume ×
harga satuan; item tanpa harga satuan RKAS diisi jumlah langsung);
(3) tersimpan sebagai baris **Rencana Belanja** (`rpd_plans`; alokasi
itemnya di `rpd_items`) pada tabel rencana, dapat diubah/dihapus, lalu
alur diulang. Kategori baris rencana ditentukan dari itemnya (seragam,
atau item beralokasi terbesar bila campuran); rekap Tunai/Non Tunai dari
cara bayar per baris. Halaman kerja dan daftar dokumen menampilkan
**RKAS − Rencana Belanja = Sisa Belum Direncanakan**. Keluaran cetak
Blade + ekspor xlsx meniru tata letak format dinas (yang tercetak baris
rencana; total sebagai rumus Excel; kolom E/F rincian berisian oranye
FFC000). Migrasi sekolah `2026_11_28_000002` + `2026_11_28_000003`
(berjalan otomatis saat halaman dibuka dengan sekolah aktif). Detail di
`docs/PERIODIC_REPORT_MODULE.md` bagian "RPD Pengajuan Pencairan".
`RpdDisbursementTest` 11/140 lulus; regresi terdekat (RpdBosReportTest,
KertasKerjaGroupPageTest, SpjPeriodicReportModuleUiTest,
PeriodicReportFundSelectionTest) 29/235 lulus; QA render lokal dari dump
HTML: pemilih + form + tabel rencana tampil benar, total hidup pemilih
terverifikasi (100 × Rp 50.000 = Rp 5.000.000), angka rekap cocok.
Pemeriksaan di PC pengguna dengan data ARKAS asli tetap RVR.
Di PC: `git pull` saja (tanpa composer/migrate manual).

QA browser lanjutan 2026-11-28 (halaman Kelola Sub Kertas Kerja di PC pengguna,
diperiksa lewat tab terbawa): tata letak, tombol Tambah satu ikon, kotak cari,
tombol aksi sebaris, modal Tambah/Ubah, dan satu widget Induk dinyatakan lulus;
dua temuan kecil ditindaklanjuti di commit ini. **(1) Label dropdown Induk bisa
basi sesudah form di-reset** — membuka Ubah baris Jasa lalu Tambah membuat
label widget tetap "5.1.02.02 — Belanja Jasa" sementara nilai select sudah
kembali ke "5.1.02.01" (akar masalah di paket: `form.reset()` tidak memicu
`change`; direproduksi lokal dengan Chromium + dump halaman sebelum diperbaiki).
Perbaikan di sumber paket (`select-cari.js` menyegarkan label sesudah reset
form pemilik) menjadi rilis **laravel-tabel-form-helper v1.0.2** / CI4
**v1.2.2**; aset vendor halaman ini diperbarui di commit ini dan urutan
Ubah→Tambah terverifikasi sinkron sesudahnya. **(2) Kunci grup `lainnya_barang`
patah di tengah kata** pada kolom Kunci Grup — aturan `overflow-wrap: anywhere`
kini hanya berlaku untuk kolom Kata Kunci dan Kode; kunci grup terverifikasi
tampil satu baris utuh. Lebar 375px juga terverifikasi lokal tanpa luapan
dokumen. `KertasKerjaGroupPageTest` 6/33 lulus. Di PC: `git pull`, lalu
`composer update amwaluddinlubis/laravel-tabel-form-helper` (sesudah rilis
v1.0.2 terbit), lalu Ctrl+F5.

Pembaruan GUI lanjutan 2026-11-28: sesudah aset helper final ditarik, pengecekan
browser menemukan pagination ganda, aksi Hapus membungkus label, dan tabel
meluap pada viewport mobile. `table-ui-standardization.js` kini melepas tabel
bertanda `data-paginasi`; styling halaman menjaga pencarian jelas, aksi sebaris,
dan tabel lebar tetap di area scroll. Browser 1366×768: satu pagination helper,
tanpa overflow dokumen; 375×812: `documentWidth=360` (viewport client 360),
tabel scroll di dalam kartu, modal Tambah 360×714 muat dan Escape menutup.
`KertasKerjaGroupPageTest` 6/33, `npm run build`,
`php artisan view:cache --no-interaction`, `git diff --check`, dan parse CSS
PostCSS lulus. Pemeriksaan ini focused; matrix tema/viewport penuh tetap RVR.

Tindak lanjut masukan pengguna 2026-11-28: field pencarian memakai
surface/border/placeholder dan focus ring bertoken tema; migrator ikon
membersihkan awalan `+` sehingga tombol Tambah hanya menampilkan satu ikon;
tombol Ubah dan Kembalikan ke Bawaan memakai aksen tema; label restore serta
tombol Hapus di form/konfirmasi dipertahankan satu baris. Browser Chrome 150
tema Dark Professional sebelumnya menunjukkan field pencarian berbatas jelas
dan satu ikon Tambah. Recheck setelah pull pada 375×812 (viewport client 360):
lebar dokumen 360, satu pagination, satu widget select pencarian Induk
(`data-native-select=true`, tidak diperkaya global), Ubah bertema, dan Hapus
form satu baris merah/putih (98×40). Tombol restore tetap nowrap. Build
frontend, test halaman 6/33, Blade cache, dan `git diff --check` lulus.
Pemeriksaan tema/viewport lain tetap RVR; reload browser sempat mendapat 504
intermiten, lalu halaman berhasil dimuat untuk screenshot akhir.

Terakhir diperbarui: **2026-11-28** (Tampilan halaman Kelola Sub Kertas Kerja **dituntaskan** — sesudah perbaikan tahap pertama pengguna masih melaporkan tampilan belum rapi, dan reproduksi lokal penuh (dump HTML halaman dari tes + Chromium sandbox dengan aset aplikasi asli) menemukan tiga akar masalah lanjutan: **(1)** CSS paket masih membawa lapisan tema PBJ (aturan `body:not(.login) button ...` bertoken `--ui-*`) yang lolos ekstraksi — lapisan itu kini dibuang saat ekstraksi di `tools/sinkron.py` paket dan setiap `var(--ui-*)` dipetakan ke token paket `--ta-*`/nilai harfiah, karena nama `--ui-*` adalah milik sistem desain SPJ sendiri; **(2)** select **Induk** di modal diperkaya **dua kali** — oleh `select-cari` paket dan oleh pengaya select global SPJ (`daisy-select-dropdown.js`) — sehingga tampil dua dropdown bertumpuk; `paginasi.js` memberi `data-native-select` pada kontrol Per halaman. Versi helper Laravel yang terpasang di workspace ini masih **v1.0.0**, jadi view halaman memberi atribut yang sama pada `select[data-select-cari]` sebelum initializer global berjalan; **(3)** tombol **Tambah** bertabrakan dengan `legacy-action-icon-migrator` SPJ yang menyisipkan ikon plus otomatis — teks tombol paket tidak lagi memakai awalan "+ " dan dirender sebaris flex; tombol aksi baris `sel_aksi()` memakai kelas khusus `.tf-aksi` (kecil berbingkai, bukan pil `.tombol`) agar selaras dengan penata tombol SPJ; kotak pencarian tabel kini berbingkai dari CSS paket; sel aksi pada view dibuat `nowrap` agar Ubah/Hapus berdampingan dan baris tidak tinggi. Aset `public/vendor/tabel-form/` (CSS + paginasi.js) diperbarui di commit ini; sisi PHP helper mendapat perbaikan melalui rilis `laravel-tabel-form-helper` **v1.0.1** (perbaikan yang sama juga di paket CI4 **v1.2.1** dan sumber PBJ-REVIT `46a9fc5`). Workspace belum memperbarui dependency; shim view menjaga satu widget sampai rilis tersebut digunakan.

Sebelumnya: **2026-11-28** (Kegagalan urutan penomoran BPU pada baseline suite penuh terbukti **cacat fixture tes, bukan bug produk**: `SpjNumberingOrderService` mengurutkan paket SPJ dari momen siap (ready_at) lalu rantai identitas sumber, tetapi fixture `SpjPreflightNumberingCommandTest` dan `SpjIsolatedCancellationCommandTest` membuat paket READY tanpa mengendalikan ready_at/created_at/updated_at, sehingga pada mesin lambat paket yang dibuat lebih dulu (BPU10) selalu menang atas dasar jam pembuatan baris. Kedua fixture kini menyamakan momen siap paket-paketnya (2026-04-07 08:10:00) agar urutan ditentukan rantai identitas sumber (item 2 < 10) secara deterministik di mesin secepat apa pun. Verifikasi: kedua kelas dijalankan bersama 5 test/40 assertions lulus (sebelumnya 1 gagal; preflight juga gagal saat dijalankan sendiri). Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Perbaikan tampilan halaman Kelola Sub Kertas Kerja atas laporan pengguna bahwa GUI-nya berantakan padahal halaman lain normal — akar masalahnya CSS paket `laravel-tabel-form-helper`: hasil ekstraksi dari app.css PBJ masih membawa aturan elemen global `button { ... }` (semua tombol aplikasi menjadi pil biru) dan `table { font-size: 11.2px }` yang menimpa shell SPJ di halaman itu saja. Aset paket di `public/vendor/tabel-form/` diperbaiki: aturan tombol hanya berlaku untuk kelas `.tombol` milik helper, aturan tabel hanya untuk `table.tf-tabel` (kelas baru yang kini selalu dipasang `tabel_bantu()`), tombol Ekspor CSV paginasi.js memakai kelas `tombol kecil ekspor`, dan sisa aturan global `tbody tr:hover`/`button` transisi ikut dilingkupkan; perbaikan yang sama diterapkan ke paket sumber (Laravel + CI4) untuk rilis tambalan berikutnya. Controller halaman menormalkan tampilan daftar koma kata kunci/kode menjadi ber-spasi dan view menambah gaya khusus kartu (huruf tabel 12.5px, sel boleh patah kata). Verifikasi: `KertasKerjaGroupPageTest` 6 test lulus; pint bersih; `view:cache` bersih; visual akhir menunggu tarik pengguna + muat ulang. Baseline suite penuh pertama sejak 7 Nov juga diambil pada `4dab3b8`: 925 test/5964 assertions dengan 2 error `database is locked` (polusi berkas `database/testing.sqlite` — lulus saat dijalankan sendiri) dan 2 kegagalan urutan penomoran BPU, salah satunya (`SpjIsolatedCancellationCommandTest`) lulus sendiri sedangkan `SpjPreflightNumberingCommandTest::test_preflight_json_exposes_source_aware_canonical_order_without_numbering` tetap gagal sendiri (urutan `BPU10` sebelum `BPU02`) — pra-ada, di luar modul Laporan Periode, penyelidikan lanjutannya tercatat terpisah. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **halaman Kelola Sub Kertas Kerja dirombak menjadi tabel + form modal** atas permintaan pengguna yang menilai GUI Livewire sebelumnya terlalu rumit — halaman `/laporan-periode/grup-kertas-kerja` kini dirender helper `crud_bantu()` dari paket baru **`amwaluddinlubis/laravel-tabel-form-helper`** (versi Laravel dari paket CI4-Table-Form-Helper milik pengguna; `composer require` + aset terbit di `public/vendor/tabel-form/`, CSS/JS paket hanya dimuat di halaman ini): satu tabel berkelompok per induk dengan kolom aksi, satu modal untuk tambah/ubah, hapus lewat modal konfirmasi bersama, tombol Kembalikan ke Bawaan tetap ada. Implementasi: `KertasKerjaGroupController` (index/store/destroy/resetDefaults; validasi + gerbang Administrator sama seperti sebelumnya; balasan JSON `{ok, pesan}` untuk AJAX form modal, redirect + flash untuk biasa) menggantikan `Route::view` + komponen Livewire pada URL dan nama rute yang sama. Komponen Livewire lama (`KertasKerjaGroupManager` + blade-nya) tidak lagi dirujuk halaman dan dapat dihapus dari PC. Verifikasi: `KertasKerjaGroupPageTest` baru 6 test (render + seed bawaan, CRUD AJAX penuh, duplikat/kunci tidak sah ditolak, seed tidak menimpa editan, hapus + reset bawaan, non-admin ditolak; fixture database file terprovisioning pola WebRouteSmokeTest) + keluarga terkait (Kertas Kerja, multi-dana, UI hub, manajer lama) 21 test hijau; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` lalu `composer install`.)

Sebelumnya: **2026-11-28** (Laporan Periode: **halaman CRUD definisi sub Kertas Kerja** atas permintaan pengguna — halaman **Kelola Sub Kertas Kerja** di `/laporan-periode/grup-kertas-kerja` (tautan di hub Laporan Periode; Livewire `KertasKerjaGroupManager`, mutasi khusus Administrator): tambah/ubah/hapus definisi grup pada kedua induk dan tombol Kembalikan ke Bawaan. Seed definisi saat sinkron referensi diubah menjadi sisip-bila-belum-ada (`KertasKerjaAccountGroups::seedMissing()`) sehingga hasil editan pengguna tidak tertimpa sinkron berikutnya; halaman juga memanggil seed yang sama saat dibuka agar sembilan definisi bawaan selalu tersedia untuk dikelola. Verifikasi: `KertasKerjaGroupManagerTest` baru 6 test (seed bawaan, CRUD penuh, duplikat ditolak, seed tidak menimpa editan, reset bawaan, non-admin ditolak) + keluarga terkait 19 test hijau; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **definisi sub-rincian Kertas Kerja kini tersimpan di database pada tabel `account_hierarchies`** atas permintaan pengguna — migrasi sekolah baru menambah kolom `group_key`, `parent_code`, `match_keywords`, `match_codes`, `sort_order`, `check_order`; sembilan baris definisi (BHP, Konsumsi, Honor, Listrik, Paket Data, Sewa, Upah + dua baris Lainnya; `account_code` = induk + `#` + group_key) di-seed oleh `ArkasReferenceSynchronizationService::seedAccountHierarchy()` setiap sinkron referensi ARKAS dan tampil di Data Sinkron → Hierarki Rekening. PrintService membaca definisi dari tabel; bila belum ada, memakai aturan bawaan `KertasKerjaAccountGroups` yang isinya sama dengan seed, sehingga laporan tetap benar sebelum sinkron berikutnya. Migrasi tenant berjalan lewat SchoolDatabaseManager seperti biasa. Verifikasi: tes baru membuktikan aturan dari database mengubah klasifikasi + nama tampil; keluarga Laporan Periode + SyncedData 35 test hijau; pint bersih; `view:cache` bersih; visual tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **Konsumsi pada Kertas Kerja juga dikenali dari kode persisnya** — penetapan pengguna: rekening `5.1.02.01.01.0052` dan `5.1.02.01.01.0055` selalu masuk sub Belanja Konsumsi / Makan Minum walau nama rekeningnya tidak memuat kata kunci konsumsi/makanan dan minuman; kata kunci nama tetap berlaku untuk kode lain. Tes klasifikasi diperluas dengan baris 0055 bernama tanpa kata kunci; `KertasKerjaReportTest` 8 test hijau; pint bersih. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **sub-rincian di dalam Belanja Barang dan Belanja Jasa pada Lembar Kertas Kerja** atas permintaan pengguna — di bawah induk `5.1.02.01` tampil sub Belanja Barang Habis Pakai dan Belanja Konsumsi / Makan Minum; di bawah induk `5.1.02.02` tampil sub Belanja Honor, Belanja Listrik, Belanja Paket Data / Internet, Belanja Sewa, dan Belanja Upah. Kode hierarki tidak berubah (sub tanpa kode sendiri, tercetak miring menjorok di bawah induknya). Pengelompokan dari nama rekening rincian di bawah induk: kata kunci konsumsi diperiksa lebih dulu, lalu habis pakai atau awalan kelompok BAS `5.1.02.01.01`; jasa memakai kata kunci honor/listrik/paket data/internet/sewa/upah; sisa masuk baris Lainnya agar jumlah sub selalu sama dengan induknya; sub tanpa nilai disembunyikan. Berlaku anggaran + realisasi di semua varian (tahunan/semester/triwulan) dan ikut ke Excel. Verifikasi: tes baru `test_sub_classification_under_barang_and_jasa`; keluarga Laporan Periode 46 test/423 assertions lulus; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **Lembar Kertas Kerja kini juga per Triwulan dan per Semester** atas permintaan pengguna — registry menjadi 52 slot (triwulan 13, semester 13), key tetap 21. Varian periode: kop menambah baris `TRIWULAN : … TAHUN : …` / `SEMESTER : … TAHUN : …`, tanggal tanda tangan menjadi akhir bulan terakhir periode; Tabel 1 dibatasi periode — anggaran dari jumlah pecahan `rapbs_periode` yang bulannya masuk cakupan (bukan pagu tahunan), realisasi hanya baris kas bulan cakupan; Tabel 2 membagi periode ke ember sub-periode (semester = dua triwulannya, triwulan = tiga bulannya, tahunan tetap Tahap I/II) dengan aturan nilai yang sama per ember. Cache data Kertas Kerja kini berkunci scope+periode+sumber dana. Verifikasi: `KertasKerjaReportTest` bertambah 3 tes cakupan; subset terkait 45 test/412 assertions lulus; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: **pilihan sumber dana multi-pilih untuk seluruh laporan** atas permintaan pengguna — ada sekolah dengan lebih dari satu jenis penerimaan pada tahun yang sama. Halaman `/laporan-periode` menampilkan kotak centang Sumber Dana bila tahun aktif punya lebih dari satu sumber dana (daftar dari baris FiscalYear pada nomor tahun yang sama; pilihan awal = sumber dana aktif), diteruskan sebagai parameter `dana[]` ke Cetak/PDF/Excel dan URL Livewire. `SpjPeriodicReportUseCase::fundSelection()` mensanitasi pilihan (hanya sumber dana bertaun anggaran pada tahun aktif; kosong/tidak sah jatuh ke sumber dana aktif); transaksi difilter fiscal_year_id + fund_source_id terpilih, agregat mirror memakai `kasMatchesFunds()` baru (baris tanpa ID_REF_SUMBER_DANA tetap lolos), snapshot anggaran digabung per sumber dana dari revisi disahkan terakhir masing-masing (`budgetRowsForSelectedFunds()`); kop dokumen menampilkan label gabungan "BOSP Reguler + BOS Kinerja". `ActiveSpjContext` tidak berubah — pilihan hanya berlaku per pembuatan laporan. Cache data Kertas Kerja kini berkunci pilihan sumber dana. Verifikasi: `PeriodicReportFundSelectionTest` baru 3 test; keluarga Laporan Periode 50 test/472 assertions lulus; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-28** (Laporan Periode: laporan baru **Lembar Kertas Kerja** (`kertas_kerja`, scope tahunan saja) atas permintaan pengguna dari contoh resmi Dinas SDN 316 Ranto Panjang TA 2026 — registry menjadi 50 slot/21 key. Presentasi `kertas_kerja`: kop PEMERINTAH kabupaten + baris urusan/organisasi; Tabel 1 rincian per kode rekening — Anggaran dari snapshot revisi disahkan terakhir (kode lebih dalam dari 4 segmen digulung ke induk 4 segmennya, nama simpul kanonis Bagan Akun Standar), Realisasi dari baris kas BELANJA induk per KODE_REKENING (anak pajak dikeluarkan), kolom Sisa dan %; baris JUMLAH PENDAPATAN (realisasi = Terima Dana BOS distinct), JUMLAH BELANJA, SURPLUS/(DEFISIT). Tabel 2 Rencana Pelaksanaan Anggaran per Tahap (Tahap I = bulan 1–6, Tahap II = bulan 7–12): anggaran per tahap dari pecahan rapbs_periode per semester (preseden RPD — baris tanpa pecahan terkoordinat tidak ikut kolom tahap), anggaran pendapatan per tahap mengikuti total belanja per tahap (berimbang), realisasi pendapatan Terima Dana BOS distinct per tahap; baris pembiayaan selalu 0 karena tidak ada sumber datanya. Tanda tangan tunggal Mengetahui/Kepala Sekolah bertanggal 31 Desember tahun anggaran. Cetak/PDF A4 portrait via partial baru `report-kertas-kerja-1`; Excel memakai penulis tabel generik dari baris Tabel 1; lebar kolom via `config('spj.periodic_report_column_widths.kertas_kerja')`. Verifikasi: `KertasKerjaReportTest` baru 4 test; keluarga Laporan Periode (KertasKerja, Registry Feature+Unit, Printable, ModuleUi, LaporanBhpBma, RpdBos) 39 test/372 assertions lulus; pint bersih; `view:cache` bersih; visual/browser runtime tetap RVR. Di PC: `git pull` saja.)

Sebelumnya: **2026-11-18** (tautan transaksi Bahan/Upah PEMELIHARAAN kini boleh diubah saat paket `NUMBERED` — keputusan pengguna, menyusul laporannya bahwa select Bahan pada Isian Manual abu-abu pada paket bernomor: gerbang lama `isEditable()` hanya membuka DRAFT/READY dan kartu kategori ikut dimatikan fieldset kunci form. Kontrak baru `SpjPackage::isMaintenanceLinkEditable()` (DRAFT/READY/NUMBERED) dipakai `MaintenanceTransactionLinkController::update` — FINAL/CANCELLED tetap ditolak 423 dengan pesan yang disesuaikan — dan atribut `data-editable` partial pemeliharaan. `manual-form.blade.php`: kartu kategori dipindah ke luar fieldset kunci agar select tautan buatan JS tidak ikut dimatikan fieldset; select kategori memakai prop `disabled` komponen `x-ui.select` dan radio SiPLah memakai `@disabled` saat paket tidak editable, sehingga kunci NUMBERED/FINAL untuk kontrol tersebut tidak berubah. Spanduk "Isian terkunci" menyebut pengecualian ini. Tautan dinilai koreksi non-substansi pola §4.2: tidak mengubah nomor, nilai, kategori, atau lifecycle; dokumen belum FINAL memakai tautan terbaru pada generate berikutnya dengan nomor sama. `SPJ_DESIGN_DECISIONS.md` §4.4 dan `.ai/rules/index.md` §5 diselaraskan. Evidence: tes baru `MaintenanceTransactionLinkTest::test_update_is_allowed_when_package_is_numbered_but_rejected_when_final` dan `SpjMaintenanceLinkWorkspaceTest::test_maintenance_partial_marks_links_editable_for_numbered_but_not_final_package`; per-berkas hijau: MaintenanceTransactionLink 4, SpjMaintenanceLinkWorkspace 3, SpjMainTabsRendering 9, SpjConsumptionParticipantUi 4, SpjPersonInCharge 2, SpjAuthorizationContextHardening 6, MaintenanceDocumentContext 1; pint bersih, `view:cache` bersih, `git diff --check` bersih; browser/runtime tetap RVR. Di PC: `git pull` saja — tidak ada perubahan JS/CSS sehingga `npm run build` tidak diperlukan.)

Sebelumnya: **2026-11-18** (KOREKSI aturan tanggal kandidat **PEMELIHARAAN** atas laporan operator: **BPU16 tidak muncul** pada paket 21 SDN 316 Ranto Panjang (npsn 10208246). Penyebab: `candidateQuery()` hanya menerima kandidat dengan `mkas.sx_tanggal >= tanggal transaksi aktif`; BPU16 bertanggal 2026-03-09 sedangkan transaksi paket (BPU21, "Upah Pengecatan Ruang Kelas") bertanggal 2026-03-11, sehingga bahan yang memang dibeli lebih dulu selalu terbuang. Aturan baru **role-aware** di `MaintenanceTransactionLinkController`: bila transaksi aktif berperan `labor` (upah), kandidat diberi jendela mundur `MATERIAL_LOOKBACK_DAYS = 30` hari; arah bahan -> upah tetap hanya transaksi pada/setelah tanggal transaksi. Guard `update()` otomatis ikut karena memakai query yang sama. Evidence: respons live transaksi 21 naik dari 54 menjadi 73 kandidat dan memuat `BPU16 - Pembelian bahan pengecatan ruang kelas...`; dropdown live paket 21 berisi 74 opsi (placeholder + 73) dan BPU16 terlihat di menu; `MaintenanceTransactionLinkTest` 5 passed (13 assertions) termasuk dua test baru untuk kedua arah. Dokumentasi aturan diperbarui di `USER_SCENARIOS.md` dan `GUI_STANDARDIZATION.md` §16.)

Sebelumnya: **2026-11-18** (perbaikan kontrol **Bahan/Upah** PEMELIHARAAN pada Isian Manual: dropdown kustom pembungkus `x-ui.select` tetap mati walau select aslinya sudah aktif. Akar masalah di `resources/js/daisy-select-dropdown.js` - `trigger.disabled` hanya disalin sekali saat enhancement, sedangkan select Bahan/Upah dibuat dalam keadaan `disabled` lalu diaktifkan setelah fetch kandidat dan `render()`, sehingga tombol kustom tetap `disabled`; pola ini berlaku untuk semua select dinamis yang lahir terkunci. Perbaikan: `syncDisabledState()` menyinkronkan `trigger.disabled` dari `select.disabled` (fieldset induk tetap ditangani native oleh browser karena trigger berada di dalam fieldset yang sama), dipanggil saat init dan lewat MutationObserver atribut `disabled`; guard `open()` memakai keadaan yang sama. Evidence: probe DOM live pada `/spj?tab=paket&package_id=21&package_tab=isian` dan `/spj?tab=paket&package_id=66&package_tab=isian` (SDN 316 Ranto Panjang, kedua paket DRAFT) - sebelum perbaikan trigger bertahan `disabled=true` setelah select diaktifkan, sesudah perbaikan menjadi `false`; select Bahan pada paket 66 berisi 22 opsi kandidat dan klik trigger membuka menu; `node --check` bersih; `npm run build` sukses (bundle `app-DyjDnU0n.js` memuat `syncDisabledState`). Verifikasi mobile/tablet tetap RVR.)

Sebelumnya: **2026-11-09** (KOREKSI aturan urut SPJ pada hari yang sama — keputusan pengguna menggantikan aturan datetime create no_bukti yang baru ter-push di `f3d7615`, karena di data asli urutan create ARKAS justru membuat penomoran makin tidak sesuai harapan pengguna: urutan nomor SPJ utama kini mengikuti **timestamp paket dinyatakan siap dinomori (READY)**. Kolom baru `spj_packages.ready_at` (migration `2026_11_09_000001_add_ready_at_to_spj_packages_table`) dicap `now()` pada transisi DRAFT → READY di `SpjPackageLifecycleUseCase::markReadyResult` — satu-satunya jalur produksi menuju READY; rollback numbering mengembalikan paket ke DRAFT sehingga penyiapan ulang selalu mencap ulang. Registry `order_rule` SPJ menjadi `PACKAGE_READY_AT`; kunci urut di `SpjNumberingOrderService`: ready_at (paket legacy tanpa ready_at jatuh ke `updated_at`, lalu `created_at` paket), komponen waktu dipotong ke detik, seri dipecahkan rantai identitas sumber — deterministik; percobaan fallback mikrodetik terbukti tidak stabil pada `SpjIsolatedNumberingCommandTest` (BPU02/BPU10 bergantian menang) dan diperbaiki dengan pemotongan detik ini + fixture kini menyatakan `ready_at` eksplisit (BPU02 siap 08:00 < BPU10 09:00, tetap bernomor pertama walau dibuat belakangan). Pesan penolakan penomoran satuan untuk SPJ disesuaikan ke urutan READY. Dokumen pendukung tetap `EVENT_DATE`; tanggal dokumen SPJ tetap tanggal transaksi; nomor terbit tidak berubah. `.ai/rules/index.md`, `SPJ_DESIGN_DECISIONS.md` §17.1 butir 11, dan `NUMBERING_CORRECTION_AND_ROLLBACK.md` §11 diselaraskan. Verifikasi per berkas: DocumentNumberingWorkflow 16 passed, SpjIsolatedNumberingCommand 2 passed dua run berurutan, LivewireMutationAuthorization 6, SpjCategoryLifecycleRegression 2, SpjLifecycleHardening 5, SpjQuarterNumberingDerivatives 2, keluarga Policy/PreNumbering/Rollback/CancelledBlocker/FormatSettings/PeriodKeyLock/NumberedDescriptionCorrection/ConfirmationModalUi hijau; pint bersih. Di PC: `git pull`, lalu jalankan migrasi basis data sekolah lewat tombol **Migrasi** pada halaman Pengaturan Database Aktif (`SchoolDatabaseManager::migrate`) agar kolom `ready_at` terbentuk di basis data sekolah.)

Sebelumnya: **2026-11-09** (urutan nomor SPJ utama diselaraskan ke urutan nomor BKU ARKAS atas permintaan pengguna — **aturan ini DIGANTIKAN entri koreksi di atas pada hari yang sama**. Registry canonical `SpjNumberingDocumentRegistry` kini menyatakan `order_rule` per jenis dokumen: SPJ = `BKU_CREATED_AT`, jenis lain tetap `EVENT_DATE`. Kunci urut SPJ di `SpjNumberingOrderService` kini komponen pertamanya **datetime create no_bukti** (`source_created_at` = CREATE_DATE kas umum paling awal pada transaksi), disusul last update sumber lalu rantai identitas sumber; sebelumnya tanggal transaksi yang didahulukan, sehingga entri susulan/backdate membuat nomor SPJ menyimpang dari urutan BKU. Transaksi tanpa timestamp sumber jatuh ke awal hari tanggal transaksinya. Tanggal dokumen SPJ (= tanggal transaksi) dan urutan dokumen pendukung — PESANAN/BAP/BAST/SPK/RAB/Surat Tugas mengikuti tanggal dokumennya masing-masing — TIDAK berubah. Nomor yang sudah terbit tidak berubah; aturan baru berlaku pada penomoran berikutnya dan penyejajaran nomor lama hanya lewat rollback numbering yang sah. Tes baru `DocumentNumberingWorkflowTest::test_spj_numbers_follow_bku_created_at_even_when_transaction_date_order_is_reversed`. Verifikasi: DocumentNumberingWorkflow 16 passed/67 assertions; SpjAutomaticNumberingPolicy + SpjPreNumberingRegression + SpjNumberingRollback + SpjCancelledNumberingBlocker + DocumentNumberFormatSettings + SpjNumberingPeriodKeyLock 25 passed; SpjQuarterNumberingDerivatives 2 passed; SpjIsolatedNumberingCommand + SpjNumberedDescriptionCorrection + SpjNumberingConfirmationModalUi 11 passed; pint bersih. Dua test Derivatif sempat gagal identik pada tree bersih karena `database/testing.sqlite` sandbox belum termigrasi — artefak lingkungan, lulus sesudah migrasi DB utama testing.)

Sebelumnya: **2026-11-07** (Laporan BHP/BMA: kolom **Satuan** ditambahkan — dari `SATUAN` payload rapbs_periode via rantai `ID_RAPBS_PERIODE`, `-` bila tak tersedia — dan kolom **Uraian** kini memakai deskripsi item isian manual operator (`transaction_items.item_description`, peta overlay yang sama dengan BKU) bila diisi, fallback `URAIAN` mirror; permintaan pengguna. Tabel menjadi 10 kolom; lebar konfigurasi disesuaikan. `LaporanBhpBmaTest` diperluas: fixture satuan pada periode + overlay operator yang menang atas uraian mirror).

Sebelumnya: **2026-11-07** (keluarga konsumsi Laporan BHP dilengkapi: pengecekan kode `5.1.02.01.01.0055` oleh pengguna menunjukkan rincian itu adalah Belanja Makanan dan Minuman pada Fasilitas Pelayanan Urusan Pendidikan — juga konsumsi, belum tercakup pada koreksi sebelumnya (`d78e603`). `itemRecapIsKonsumsi()` kini mengeluarkan seluruh keluarga makanan/minuman: `0052` Rapat, `0053` Jamuan Tamu, `0055` Fasilitas Pendidikan, `0056` Fasilitas Kesehatan, `0057` Fasilitas Sosial, `0058` Aktivitas Lapangan; `0054` Penambah Daya Tahan Tubuh tetap barang. Fixture tes ditambah baris `0055`).

Sebelumnya: **2026-11-07** (koreksi klasifikasi Laporan BHP: konsumsi TIDAK masuk Barang Habis Pakai — versi awal yang ter-push pada `a88bf3f` memasukkan seluruh awalan `5.1.02.01.01` termasuk makanan/minuman. Pembedanya kode rekening rincian objek, bukan uraian: `5.1.02.01.01.0052` Makanan dan Minuman Rapat, `0053` Jamuan Tamu, `0058` Aktivitas Lapangan (Bagan Akun Standar; selaras kategori `makan` BPK Dinas) kini dikeluarkan dari `laporan_bhp` via `itemRecapIsKonsumsi()`. `LaporanBhpBmaTest` diperluas dengan fixture ketiga kode konsumsi dan ekspektasi total yang terkoreksi).

Sebelumnya: **2026-11-07** (Laporan Barang Habis Pakai + Laporan Belanja Modal / Aset ditambahkan ke Laporan Periode atas permintaan pengguna, meniru ekspor resmi ARKAS SDN 316 Ranto Panjang — key baru `laporan_bhp`/`laporan_bma` terdaftar di keempat scope; registry menjadi 49 slot/20 key. Presentasi bersama `item_recap`: satu baris per barang dari baris kas BELANJA mirror; klasifikasi dari KODE_REKENING (BHP = `5.1.02.01.01%`, BMA = `5.2.%`); jumlah dari VOLUME, harga satuan = JUMLAH/VOLUME mengikuti penurunan ARKAS, anak pajak dikeluarkan, kode kegiatan via rantai BKU; kolom ID Barang diisi `-` karena mirror tidak membawa kode barang. Cetak/PDF A4 landscape via partial baru `report-item-recap-1`, Excel memakai penulis tabel generik. Tes Unit registry yang basi sejak paket bulanan 24 Okt (daftar bulanan + total 37) diselaraskan ke kontrak aktual. Verifikasi: `LaporanBhpBmaTest` baru 5 test/63 assertions; keluarga Laporan Periode (Registry Feature+Unit, BpkDinasFormat, ModuleUi, Printable) 21 test lulus; suite penuh 775 lulus dengan 12 kegagalan pra-ada yang identik dengan baseline sebelum perubahan (di luar modul ini); pint bersih; visual/browser runtime tetap RVR).

Sebelumnya: **2026-10-24** (perbaikan inkonsistensi RPD bulanan pada data nyata sekolah 10260756 — RPD bulan 4 dan bulan 6 sama-sama menjumlah seluruh pecahan TW II pada kolom Jumlah karena pencocokan pecahan memakai OR bulan/triwulan sementara resolver selalu menurunkan `__QUARTER_NUMBER` dari bulan pecahan; pencocokan scope bulanan di `rpdData` kini memakai preseden bulan: pecahan berkoordinat bulan hanya cocok pada bulannya sendiri, pecahan triwulan-saja tetap cocok per triwulan induk; scope triwulan/semester tidak berubah. Reproduksi dikunci tes baru `RpdBosReportTest::test_rpd_monthly_allocation_matches_only_its_own_month_fraction` (sebelum perbaikan: April terbaca 1.500.000, seharusnya 400.000); verifikasi: RpdBosReportTest 17 test/159 assertions + regresi keluarga Laporan Periode 63 test/582 assertions lulus, pint bersih).

Sebelumnya: **2026-10-24** (Laporan Periodik Bulanan dilengkapi 4 format atas permintaan pengguna — `format_k7`, `format_k2`, `rpd_bos`, dan `bos_a1` kini terdaftar di scope bulanan; `rekapitulasi_pengeluaran_dana_bos` (K7A) memang sudah ada di bulanan; registry menjadi 41 slot/18 key dengan paket bulanan 14 laporan. Semantik bulanan: K7 dan A-1 memakai transaksi bulan terpilih (aturan penerimaan BOS Tahap/2 tetap khusus triwulan); K-2 tetap berkolom TW I–IV dengan batas kumulatif triwulan yang memuat bulan terpilih, label periode nama bulan, dan rentang satu bulan; RPD memakai satu kolom realisasi bulan terpilih, baris identitas `BULAN`, `month_range` `BULAN <NAMA> <TAHUN>`, dan pencocokan pecahan alokasi per bulan atau per triwulan induk. Cetak/PDF/Excel mengikuti presenter yang sama (column-agnostic). Verifikasi terfokus: Registry + FormatK7Monthly (baru) + FormatK2 + RpdBos + BosA1 = 39 test/361 assertions lulus; regresi keluarga Laporan Periode (Printable, ModuleUi, SidebarNavigation, RekapBudgetRealization, BpkDinasFormat, K7bK7c, BkuOfficialLedger, MirrorPeriodScope) = 40 test/372 assertions lulus; pint bersih; visual/browser runtime tetap RVR).

Sebelumnya: **2026-10-21** (scope semester Laporan Periode diperluas — `format_k2` dan `rpd_bos` kini tersedia di semester: K-2 merender dua kolom `Semester I`/`Semester II` dengan Semester II kumulatif, RPD memakai kolom Triwulan I–II / III–IV alih-alih kolom bulan; bug regresi kolom RPD semester ditemukan lewat render data nyata dan diperbaiki - variabel perulangan pecahan periode di `rpdData` menimpa parameter scope/period (`$period`) sehingga baris berkoordinat periode jatuh ke kolom bulan, kini `$periodRow`, dan `$totals` diinisialisasi sebelum cabang sumber dana agar laporan tetap terbentuk saat sumber dana belum terpilih; Excel `writeK2`/`writeRpd` dan partial cetak dibuat column-agnostic; registry menjadi 37 slot/18 key dengan label K7A "Rekapitulasi Pengeluaran Dana BOS (K7A)"; aturan A-1 dikonfirmasi pengguna — kolom Belanja Modal dari kode rekening (`5.2` modal, `5.2.02` Peralatan dan Mesin, `5.2.05`/`5.2` lain Aset Tetap Lainnya), jabatan penanda tangan "Bendahara / Pemegang Kas", dan sel nominal tanpa prefix `Rp ` (`1.000.000`, nol `-`); focused verification FormatK2ReportTest 9 test/105 assertions, RpdBosReportTest 14 test/136 assertions, registry+printable+moduleUi 13 test/103 assertions, regression gabungan 11 kelas 80 passed/776 assertions;aturan protected file dihapus — `dashboard.blade.php` dan `students/index.blade.php` kini mengikuti aturan umum; Jumlah/Vol/Satuan/Tarif RPD BOS kini mengikuti alokasi periode terpilih dari `arkas_mirror_rapbs_periode` dan baris berjumlah 0 tidak ditampilkan; laporan Rekapitulasi Pengeluaran Dana BOS (K7A) kini berorientasi A4 landscape agar grid 7 SNP x 12 sub program tidak terpotong dan label K7A diseragamkan di keempat scope (dikunci `RekapBudgetRealizationTest` 6 test/64 assertions dan `BpkDinasFormatTest` 3 test/33 assertions); blok K7A dan BPK dipisah menjadi partial `reports/report-rekap-bosp-1.blade.php` dan `reports/report-bpk-1.blade.php` (menggantikan `partials/bpk-dinas.blade.php`) dengan lebar kolom berupa array yang dapat dikustom lewat `config('spj.periodic_report_column_widths')` dan fallback default di partial; Format BOS K-2 kini kumulatif per triwulan — kolom TW setelah periode terpilih = 0 dan Jumlah = kumulatif, bagian II Belanja Lainnya dihapus dari cetak/Excel; lebar kolom cetak Laporan Periode menjadi array persentase via `<colgroup>` dengan focused verification 48 test / 485 assertions; placeholder workbook master SPJ v7 kini diselaraskan pada registry/resolver tanpa mengubah file XLSX sumber, validator paket pass; full CI dan browser/PDF runtime tetap RVR; kontrak `SPJ_COVER` kini mendaftarkan `NAMA_SEKOLAH`, `NPSN`, `NAMA_REKENING`, dan `PENERIMA_PENYEDIA` sebagai placeholder optional — template master v7 SD-5 (cover memuat kop, NPSN, nama rekening, dan penyedia) lolos validator 0 error/0 warning; focused verification SpjSupplementaryTemplateContractTest + DocumentTemplatePlaceholderInspectorTest 16 test/205 assertions dan SpjGeneratedDocumentRegressionTest 3 test/31 assertions).

> Repository canonical saat ini adalah `amwaluddinlubis-code/raw-rkas` dan menggunakan satu branch aktif: `main`.

Pembaruan **2026-10-23** (navbar Tahap 1 — Keluar lengket + tombol ciut): hasil audit navbar (kode + visual live) dieksekusi sebagian. (1) Sidebar `components/layouts/tailwind-app.blade.php` kini flex-column: zona brand+menu menggulir (`min-h-0 flex-1 overflow-y-auto`, padding lama dipertahankan), sedangkan form **Keluar menjadi kaki sidebar lengket** (`shrink-0`, garis atas `var(--app-sidebar-line)`) — selalu terlihat tanpa menggulir sidebar, termasuk saat grup SPJ & Laporan terbuka penuh di layar 1080p dan pada drawer mobile. (2) Tombol ciut/luaskan di topbar diberi `shrink-0` agar tidak menyusut menempel ke nama sekolah pada keadaan ciut. Temuan audit lain (grup SPJ & Laporan 9+4 item, label "Pajak Sinkronisasi", item aksi "Sinkron Semua ARKAS", duplikasi Keluar/Kelola Pengguna dengan dropdown profil) dicatat sebagai Tahap 2 — belum dieksekusi, menunggu keputusan operator. Evidence: `php artisan view:cache` bersih; `npm run build` sukses; `GuiAudit09To13SourceReadinessTest` 23 passed, `RkasBudgetUiTest` 6 passed, `ArkasFixedMirrorTest` 3 passed, `SpjMainTabsRenderingTest` 9 passed, `SpjConsumptionParticipantUiTest` 4 passed. Operator perlu `npm run build` setelah pull.

Pembaruan **2026-10-23** (pemecahan `spj/index` Tahap 2 — skrip pratinjau menjadi modul JS): `<script>` inline 108 baris di kaki `resources/views/spj/index.blade.php` (modal pratinjau template + hitungan pilihan massal maks. 20 + pratinjau massal) diekstrak **persis** ke modul baru `resources/js/spj-template-preview.js` (isi terverifikasi identik setelah dedentasi) dan didaftarkan di `resources/js/bootstrap.js` mengikuti pola modul SPJ lain; delegasi penuh di `document` dipertahankan agar modal tetap berfungsi pasca navigasi SPA. Index kini **185 baris** (dari 412 sebelum Tahap 1). Test diselaraskan ke rumah baru perilaku: asersi JS di `SpjMainTabsRenderingTest` & `SpjReportLayoutTest` kini membaca modul JS; sekalian diperbaiki 3 kegagalan lama sisa Tahap 1 di `SpjReportLayoutTest` (tag Livewire monitoring, route bulk-finalize, token permukaan, dan pemakaian `SpjDisplay::typeLabel` kini dibaca dari partial `monitoring`/`category-card`). Evidence: `node --check` bersih; isi modul identik dengan skrip lama; `php artisan view:cache` bersih; `npm run build` sukses dan string "Pratinjau Massal" ada di bundle; 70 test hijau (MainTabs 9, ReportLayout 15, PreviewPdf 10, ActiveContractsGuard 4, GuiAudit 23, ConsumptionParticipantUi 4, PersonInCharge 2, PackageNavigationButtons 3); `pint --dirty` lulus. Operator perlu `npm run build` setelah pull.

Pembaruan **2026-10-23** (navbar Tahap 2 — penataan grup & label): (1) Urutan grup sidebar kini Dashboard, Asisten, **SPJ & Laporan**, Keuangan, Referensi, Data & Integrasi, Administrasi — grup inti naik tepat di bawah Asisten. (2) Di dalam SPJ & Laporan ditambah caption sub-grup kecil: **Laporan** (di atas blok laporan dinamis) dan **Konfigurasi** (di atas Template Dokumen/Format Penomoran, tampil untuk operator+). (3) Label menu "Pajak Sinkronisasi" dipersingkat menjadi **Pajak**; tooltip Asisten diselaraskan dengan labelnya. (4) Item aksi **Sinkron Semua ARKAS** diberi pemisah garis atas + jarak di dalam grup Data & Integrasi agar terbaca sebagai aksi, bukan halaman. (5) Duplikasi **Manajemen User di dropdown profil dihapus** (tetap ada di grup Administrasi); dropdown kini hanya identitas + Keluar. (6) **Nama sekolah di topbar menjadi tautan ke halaman Ganti Sekolah** (`schools.select`). Menu "Tahun Anggaran" DIPERTAHANKAN: halaman tujuannya adalah penentu konteks kerja lengkap (sekolah + tahun + sumber dana), bukan sekadar duplikat pemilih tahun topbar. Evidence: `php artisan view:cache` bersih; `npm run build` sukses; 47 test hijau (`GuiAudit09To13SourceReadinessTest` 23, `RkasBudgetUiTest` 6, `ArkasFixedMirrorTest` 3, `SpjMainTabsRenderingTest` 9, `SpjConsumptionParticipantUiTest` 4, `SpjPersonInChargeTest` 2). Operator perlu `npm run build` setelah pull.

Pembaruan **2026-10-22** (Tahap 1 pemecahan `spj/index.blade.php` menjadi partial): tiga blok inline diekstrak tanpa mengubah markup yang dirender — (1) `spj/partials/package/category-card.blade.php` (kartu kategori SPJ: select + konteks sebaris + petunjuk), (2) `spj/partials/package/manual-form.blade.php` (persiapan data `@php` + form Isian Manual lengkap: kunci isian, fieldset, kartu kategori via include, Data Umum + fieldset per kategori, sticky actions Prev/Simpan/Next), (3) `spj/partials/monitoring.blade.php` (seluruh isi tab Monitoring: ringkasan tindak lanjut, Bulk Final, Penomoran Triwulan, Status periode, antrean transaksi tertunda). `spj/index.blade.php` menyusut 412 → 293 baris (kerangka halaman + pembungkus tab + include). `SpjPackageNavigationButtonsTest` disesuaikan: hitungan `package_tab=isian` kini membaca partial manual-form (maksud asersi dipertahankan) + asersi include manual-form. Sisa inline terbesar berikutnya: `<script>` pratinjau template ±108 baris di kaki index (kandidat modul `resources/js`, tahap terpisah). Evidence: `php artisan view:cache` bersih; `SpjMainTabsRenderingTest` 9 passed, `SpjPackageNavigationButtonsTest` 3 passed, `GuiAudit09To13SourceReadinessTest` 23 passed, `SpjConsumptionParticipantUiTest` 4 passed, `SpjPersonInChargeTest` 2 passed.

Pembaruan **2026-10-22** (konteks kategori dirender server-side — tindak lanjut grid Isian Manual): inspeksi browser terhadap aplikasi live (paket 66) membuktikan panel Bahan tetap jatuh sebagai blok terpisah selebar kolom kategori tepat di bawah select Kategori (tepi kanan kedua kontrol sejajar; paragraf petunjuk masih utuh di DOM) — konteks kategori yang dibuat runtime oleh `spj-package-manual-category.js` tidak pernah menempati kolom grid di samping kategori pada halaman live. Perbaikan struktural: konteks kategori kini dirender langsung oleh Blade di dalam grid kategori (`spj/index.blade.php`) sebagai `lg:col-span-3` — panel BARANG berisi radio SiPLah/Non SiPLah (keadaan awal mengikuti `is_siplah`/`payment_method`, Non SiPLah nonaktif untuk sumber SiPLah) dan panel PEMELIHARAAN berisi `data-spj-maintenance-quick-slot`; paragraf petunjuk dipindah ke bawah grid. Di `spj-package-manual-category.js`, `bindCategoryContext()` mengikat konteks bawaan Blade (listener radio UI-only, seed `lastNonSiplahPayment`, dispatch `spj:category-context-ready` untuk strip nomor otomatis; dijaga flag dataset agar tidak ganda), sedangkan jalur pembuatan DOM lama menjadi fallback dengan pencarian grid/bidang via `closest('[data-spj-category-grid]')`/`closest('[data-spj-category-field]')`. Grid kategori (`lg:grid-cols-4`, bidang `lg:col-span-1`) dipertahankan persis seperti sebelumnya. Evidence: `php artisan view:cache` bersih; `node --check` lolos; `npm run build` sukses dan CSS hasil build memuat `lg:col-span-3`; `SpjMainTabsRenderingTest` 9 passed, `SpjConsumptionParticipantUiTest` 4 passed, `SpjPersonInChargeTest` 2 passed. Operator tetap perlu `npm run build` setelah pull.

Pembaruan **2026-10-22** (grid formulir Isian Manual satu baris): dua perbaikan tata letak atas temuan operator pada paket 66. (1) Kartu Kategori SPJ: grid `lg:grid-cols-4` + bidang kategori `lg:col-span-1` kini dirender langsung di Blade (`spj/index.blade.php`), tidak lagi bergantung pada mutasi kelas runtime `spj-package-manual-category.js` — select Kategori dan panel konteks di sampingnya (radio SiPLah/Non SiPLah untuk BARANG, select tautan Bahan/Upah untuk PEMELIHARAAN) tampil satu baris pada layar lebar; JS tetap menemukan konteks yang sama dan petunjuk kategori tetap dihapus JS seperti sebelumnya. (2) Penanggung Jawab Kegiatan pada `partials/package/common.blade.php`: pemilih pencarian nama pegawai dan field NIP PJ kini satu baris (nama fleksibel, NIP `sm:w-72` di kanan; bertumpuk hanya di layar sempit), dropdown hasil pencarian tetap menempel pada field nama. Evidence: `php artisan view:cache` bersih; `SpjConsumptionParticipantUiTest` 4 passed, `SpjMainTabsRenderingTest` 9 passed, `SpjPersonInChargeTest` 2 passed. Operator perlu `npm run build` setelah pull agar kelas grid baru masuk bundle CSS.

Pembaruan **2026-10-22** (penyelarasan kontrak daftar hadir/upah dengan master SD-5-FIX-2): pemeriksaan dua sheet baru pada master unggahan operator (`TPL_DAFTAR_HADIR_PEMELIHARAAN`, `TPL_DAFTAR_PENERIMA_UPAH`) menemukan desain sheet sudah sesuai mesin (kolom contoh `HARI_TANGGAL`/`HARI_NAMA`, baris `UPAH_*`, semua sel string bersih), tetapi kontrak awal keliru di dua titik dan satu marker sheet tidak dikenal. Kontrak `DAFTAR_HADIR_PEMELIHARAAN` diselaraskan ke pola dokumen pemeliharaan (SPK/RAB berkunci nomor SPK): `required` kini `NOMOR_SPK` + `TANGGAL_SPK` (menggantikan `NOMOR_SPJ`, yang turun menjadi `optional`). Kontrak `DAFTAR_PENERIMA_UPAH` menerima `DESA`, `NOMOR_RAB`, `TANGGAL_RAB`, `TANGGAL_DOKUMEN`, dan `NAMA_PENERIMA` sebagai `optional`. Marker `{{NAMA_PENERIMA_UTAMA}}` pada sheet tidak dikenal engine — nama kanonisnya `{{NAMA_PENERIMA}}` (sama-sama `effective_receipt_recipient_name`); perbaikan sisi template ada pada salinan master FIX, berkas asli operator tidak diubah. Evidence: `SpjTemplateValidator::validateFile` atas master asli — hadir 0 error/0 warning setelah penyelarasan kontrak, penerima tinggal 1 error marker tak dikenal; atas salinan FIX kedua sheet 0 error/0 warning. Test baru di `SpjSupplementaryTemplateContractTest` mengunci kontrak kedua tipe + set marker persis master.

Pembaruan **2026-10-22** (Penanggung Jawab Kegiatan + daftar hadir/upah pemeliharaan): (1) Dua tipe dokumen pendukung pemeliharaan terdaftar di `SpjDocumentTypeRegistry` (total 15 tipe): `DAFTAR_HADIR_PEMELIHARAAN` (sheet `TPL_DAFTAR_HADIR_PEMELIHARAAN`) dan `DAFTAR_PENERIMA_UPAH` (sheet `TPL_DAFTAR_PENERIMA_UPAH`), khusus kategori PEMELIHARAAN dengan kontrak placeholder mengikuti pola dokumen konsumsi; berkas template pendamping lolos `SpjTemplateValidator` 0 error/0 warning untuk kedua tipe. (2) Ekspansi kolom hari dinamis XLSX: marker struktural `HARI_TANGGAL`/`HARI_NAMA` pada satu kolom contoh dikembangkan `SpjTemplateService::expandExcelDayColumns()` menjadi satu kolom per hari masa pelaksanaan SPK (inklusif, maksimum 92 hari) pada ketiga jalur render (unduh, `filledSpreadsheet`, kanonis Extended); tanpa tanggal pelaksanaan, marker dibersihkan dan grid contoh dipertahankan satu kolom. (3) Penanggung Jawab Kegiatan per paket: kolom snapshot `person_in_charge_name`/`person_in_charge_nip`/`person_in_charge_employee_id` pada `transactions` (migrasi school `2026_10_22_134004`), pemilih pencarian dari daftar pegawai aktif (`SpjWorkspaceUseCase::participantRoster()`, diteruskan ke view sebagai `employeeRoster`) pada Data Umum Dokumen formulir Isian Manual, penyimpanan lewat `UpdateSpjPackageDetailsUseCase`, dan placeholder `NAMA_PENANGGUNG_JAWAB`/`NIP_PENANGGUNG_JAWAB` kini terisi dari snapshot tersebut (sebelumnya selalu fallback kosong). Evidence: test baru `SpjDayColumnExpansionTest` 3 passed (periode 6 hari — tanggal dan nama hari terisi, judul merge `E13:J13`, kolom Jumlah Hari/Tanda Tangan bergeser, border sel paraf terkopi ke kolom baru dan baris pekerja sisipan, area cetak melebar; periode 1 hari; tanpa tanggal) dan `SpjPersonInChargeTest` 2 passed (simpan dari roster menjangkau placeholder; pengosongan kembali ke fallback); regresi terkait per-file hijau: `SpjSupplementaryTemplateContractTest` 12, `SpjGeneratedDocumentRegressionTest` 3, `SpjConsumptionParticipantUiTest` 4, `DocumentTemplatePlaceholderInspectorTest` 4, `SpjDateChronologyValidationTest` 2, `SpjSixCategoryE2eTest` 6, `SpjTemplateWorkbookPreservationTest` 7; pint bersih; `docs/DOCUMENT_TEMPLATE_PLACEHOLDERS.md` diselaraskan (seksi Penanggung Jawab Kegiatan + ekspansi kolom hari). Tindak lanjut operator: migrasi school baru berjalan lewat mekanisme migrasi tenant seperti biasa; unggah/impor template daftar hadir & penerima upah sebagai template aktif PEMELIHARAAN agar kedua dokumen muncul pada paket.

Pembaruan **2026-10-22** (hitungan antrean Persiapan satu query): hitungan antrean kerja tab Persiapan `/spj` di `SpjWorkspaceUseCase::preparationData()` kini dihitung dalam SATU query agregat bersyarat (`workQueueCounts()`), menggantikan 6 query COUNT terpisah per status yang berjalan pada setiap muat halaman dan setiap interaksi Livewire. Kondisi tiap status meniru persis `SpjWorkflowFilterService::apply()` — status perhatian adalah baris sumber bermasalah (`requires_reconciliation`/`SOURCE_MISSING`), dan status lain selalu mengecualikan baris tersebut; alias `needs_details` tetap mengikuti `attention`. Evidence: test baru `test_work_queue_counts_are_computed_in_one_aggregate_query` (paritas angka 7 transaksi lintas semua status + tepat satu query agregat; gagal di kode lama), `SpjPreparationFilterTest` 4 passed, `SpjTabFiltersLivewireTest` 7 passed, `SpjMainTabsRenderingTest` 9 passed, `SpjPackagePeriodFilterTest` 6 passed (per-file; run gabungan multi-file di sandbox gagal QueryException identik — artefak lingkungan yang sudah terkonfirmasi berulang), pint bersih. Dua item rencana performa lain dinilai ulang berbasis bukti dan TIDAK dikerjakan: muatan ganda halaman Penomoran (route tidak pernah muncul di `performance.log` data asli — tidak ada bukti lambat) dan pencarian LIKE payload mirror (sudah terlingkup kunci sumber terindeks; tidak ada slow query terkait di log).

Pembaruan **2026-10-22** (cache pratinjau PDF): masa simpan cache PDF pratinjau di `SpjDocumentUseCase` diperpanjang dari 10 menit menjadi 7 hari (konstanta `PREVIEW_PDF_CACHE_DAYS`), berlaku untuk pratinjau tunggal (`previewPackagePdf`) dan pratinjau massal (`previewPackages`). Aman diperpanjang karena kunci cache adalah sidik jari seluruh isi render (`packagePreviewCacheKey`: paket, transaksi beserta seluruh relasinya, template, sekolah, dan profil sekolah) — perubahan data apa pun menghasilkan kunci baru dan render ulang otomatis; TTL hanya membersihkan entri yatim yang tidak akan terpanggil lagi. Latar: analisis `performance.log` data asli 22 Okt 2026 mencatat pratinjau PDF sebagai route terberat (5–30 detik per render; satu paket dirender 7× dalam sehari dengan rata-rata 21 detik akibat TTL 10 menit). Evidence: test regresi baru `test_preview_package_cache_survives_beyond_ten_minutes` (gagal di kode lama, lulus setelah perubahan), `SpjPreviewCacheFingerprintTest` 4 passed/12 assertions, `SpjPreviewPdfTest` 10 passed/38 assertions, `SpjPreviewExcelParityTest` 1 passed/18 assertions, pint bersih. Konteks lingkungan: aplikasi operator kini dilayani Laravel Herd (migrasi dari `php artisan serve` yang satu-ulir); efek gabungan terverifikasi di PC operator (waktu server halaman login 3.257 ms → 20–36 ms).
Pembaruan **2026-10-22** (batas waktu render dokumen): fatal `Maximum execution time of 30 seconds exceeded` pada `SpjTemplateService.php:799` (titik akhir akumulasi pipeline, bukan operasi zip itu sendiri) diperbaiki dengan `set_time_limit` khusus endpoint render dokumen di `SpjDocumentUseCase` (unduh/preview PDF & Excel paket, unduh/preview PDF template, preview massal). Batas diangkat ke 180 detik (konfigurabel `SPJ_DOCUMENT_RENDER_TIME_LIMIT`, default `config('spj.document_render_time_limit')`) karena `php.ini` `max_execution_time=30` lebih pendek dari timeout proses LibreOffice (120s) di `SpjSpreadsheetPdfConverter` — request PHP mati sebelum konversi selesai. Evidence: pint bersih; `SpjPreviewPdfTest` + `SpjPreviewExcelParityTest` + `SpjDocumentGeneratorHardeningTest` 21 test/236 assertions hijau.

Pembaruan **2026-10-22** (perbaikan Saran RKAS): prioritas sumber data `RkasPlanningSuggestionService::build()` dibalik — jalur normalisasi (`arkas_rkas_items` + `arkas_bku_rows`, terpelihara per tahun + sumber dana oleh `ArkasSynchronizationServiceV2::saveRkas` dan dipakai juga oleh workspace RKAS) kini menjadi jalur utama bila tabel normalisasi terisi untuk sumber dana terkait; jalur mirror mentah turun menjadi fallback hanya untuk database yang belum pernah dinormalisasi. Akar masalah yang diperbaiki: mirror adalah snapshot mentah (di data asli SDN 316: 1.461 baris tanpa tahun/sumber dana, akumulasi ±12 lapis salinan lintas revisi) sehingga halaman Saran menampilkan total Rp 2,68 miliar vs pagu sah Rp 216 juta, dengan kelompok tanpa kode menyaru sebagai "Biaya Paket Data". `DiagnoseRkasSaranCommand` diselaraskan (label jalur mengikuti prioritas baru). Evidence: test regresi baru `test_mirror_accumulation_does_not_override_normalized_totals` (gagal di kode lama dengan 120 jt vs 15 jt; lulus setelah perbaikan), seluruh test Rkas 110 passed/637 assertions, pint bersih. Verifikasi angka akhir tetap di PC operator: setelah pull, halaman Saran harus menampilkan total pagu Rp 216.000.000 dan `spj:diagnose-rkas-saran` melaporkan jalur LEGASI.

Pembaruan **2026-10-22** (alat diagnosis Saran): perintah read-only baru `spj:diagnose-rkas-saran` (`app/Console/Commands/DiagnoseRkasSaranCommand.php`) untuk menelusuri anomali pagu Saran Perencanaan RKAS yang ditemukan pada QA browser data asli (Modul 2 "Biaya Paket Data" Rp 2.570.260.000 vs total RKAS Rp 216.000.000). Perintah menampilkan per kegiatan: total versi Saran, jumlah baris mirror yang terjumlah, baris terbesar, dan total versi sadar-revisi sebagai pembanding. Dugaan utama dari penelusuran kode: `RkasPlanningSuggestionService::mirrorRkasRows()` menjumlahkan semua baris `arkas_mirror_rapbs` tanpa filter revisi (dan baris revisi lama tidak pernah dibuang sinkronisasi), sementara `ArkasMirrorBudgetService` menyaring ke revisi terpilih — perbaikan logika Saran BELUM dilakukan, menunggu hasil diagnosis pada data asli operator (`php artisan spj:diagnose-rkas-saran --school=10208246 --year=2026`).

Pembaruan **2026-10-22** (A2 — alert & flash): bug prop `x-ui.alert` di `schools/settings` diperbaiki — 4 pemanggilan memakai `variant=` (tidak dikenal komponen; semua alert tampil gaya info) diganti `type=` (`success`/`danger`/`warning`). Flash mentah diganti komponen baku `x-ui.alert`: `dapodik/index` (sukses/error/validasi) dan `livewire/user-management` (sukses + `@error('form')`). Evidence: test yang tersentuh lulus per-file (`UserManagementTest` 5, `TallProfileMasterTest`, layout Dapodik, mounting settings); run gabungan multi-file di sandbox malam ini gagal QueryException identik (7 failed/8 passed) pada HEAD bersih maupun dengan perubahan — terkonfirmasi gangguan lingkungan VM, bukan perubahan ini.

Pembaruan **2026-10-22** (kontrak Surat Pesanan): `ALAMAT_REKANAN` diturunkan dari `required` ke `optional` pada kontrak `SURAT_PESANAN` di `SpjDocumentTypeRegistry` — menyusul penggabungan alamat, template Surat Pesanan cukup memakai `ALAMAT_PENYEDIA`; template lama yang masih memakai `ALAMAT_REKANAN` tetap sah karena penanda tetap dikenal dan terisi alias. Di dokumen lain (BAP/BAST/Invoice) penanda ini memang sudah `optional`.

Pembaruan **2026-10-22** (alamat penyedia): `ALAMAT_PENYEDIA` kini menjadi alamat penyedia kanonis hasil gabungan di `SpjTemplateService::placeholders()` — diutamakan `siplah_merchant_address` transaksi (atau `merchant_address` respons SiPlah), dan bila kosong jatuh ke alamat master `business_partners` yang sebelumnya hanya dirender oleh `ALAMAT_REKANAN`. `ALAMAT_REKANAN` dipertahankan sebagai alias nilai yang sama agar template lama tidak kosong; `SIPLAH_ALAMAT_PENYEDIA` tidak berubah (murni alamat SiPlah). Konsekuensi template: blok alamat yang menumpuk baris `ALAMAT_REKANAN` + `ALAMAT_PENYEDIA` kini mencetak alamat yang sama dua kali — template cukup memakai `ALAMAT_PENYEDIA`. Dokumentasi ownership di `docs/DOCUMENT_TEMPLATE_PLACEHOLDERS.md` diselaraskan.

Pembaruan **2026-10-22** (kop): jangkar gambar kop (`KOP_SURAT`) pada output XLSX tidak lagi terkunci di `A1`. `SpjTemplateService::fillExcelLetterhead()` kini menentukan rentang kop berurutan dari `printArea` worksheet, merge cell marker kop, lalu rentang terisi sheet (kolom marker s.d. kolom terisi terakhir); gambar di-anchor pada kolom awal rentang tersebut dan lebarnya mengikuti rentang yang sama, menggantikan fallback lebar tetap 610px yang membuat kop template tanpa `printArea` tampil sempit dan menempel kiri. Template yang isinya mulai di kolom B kini menempatkan kop tepat selebar blok isinya. Evidence: `SpjLetterheadAutofitTest` 5 test/15 assertions (2 test baru: fallback merge dan fallback rentang terisi), regresi tetangga `SpjTemplateScalarFallbackTest`, `SpjSupplementaryTemplateContractTest`, `SpjTemplateExcelHeaderFooterTest`, `SpjTemplateHtmlPreviewTest`, `SpjUnresolvedPlaceholderGuardTest`, `SpjPreviewPdfTest`, `SpjPreviewExcelParityTest` hijau (35 test), pint bersih. Dokumentasi perilaku kop di `docs/DOCUMENT_TEMPLATE_PLACEHOLDERS.md` diselaraskan.
> Branch `hardening/raw-rkas-audit` telah digabung melalui PR #1; referensi branch lama hanya dipertahankan sebagai evidence historis, bukan branch kerja aktif.

## Indeks log kemajuan per fungsi

`CURRENT_PROGRESS.md` adalah sumber kebenaran status terbaru. Riwayat per fungsi dipecah ke file berikut (2026-10-11) agar tiap file < 128KB:

| File | Isi |
| --- | --- |
| `PROGRESS_NUMBERING_LIFECYCLE.md` | Penomoran & Lifecycle Dokumen — 5 seksi |
| `PROGRESS_OFFICIAL_REPORTS.md` | Laporan Resmi & Format BOS — 4 seksi |
| `PROGRESS_QA_BROWSER.md` | QA Browser — 2 seksi |
| `PROGRESS_DOCUMENTATION.md` | Dokumentasi — 1 seksi |
| `PROGRESS_AUDIT_REALDATA.md` | Audit & Verifikasi Real-Data — 3 seksi |
| `PROGRESS_UI_UX.md` | UI/UX — 17 seksi |
| `PROGRESS_SYNCHRONIZATION.md` | Sinkronisasi ARKAS — 19 seksi |
| `PROGRESS_RKAS.md` | RKAS — 5 seksi |
| `PROGRESS_REGRESSION_CI.md` | Regression & CI — 8 seksi |
| `PROGRESS_P0_WORKSTREAMS.md` | Workstream P0 — 5 seksi |

## Status release saat ini

```text
FUNCTIONAL BASELINE : PREVIOUS VERIFIED GATE PASS / run #46
CURRENT CODE GATE   : FOCUSED VERIFICATION COMPLETE; FULL CI PENDING after Bulk Preview and Format K7 presentation changes
REAL-DATA CORE      : VERIFIED untuk audit/preflight + isolated numbering/cancel/tail rollback yang terdokumentasi
GENERATED OUTPUT    : RVR / OPERATOR QA ACTIVE
TEMPLATE OFFICE QA : RVR
BROWSER/RUNTIME     : RVR ACTIVE
LIVEWIRE MIGRATION : PHASE 1 AUDIT + PHASE 2 AUTH HARDENING COMPLETE / CODE GATE PASS
FINAL RELEASE       : NOT YET
```

P0 code/dependency integration gate terakhir terverifikasi pada run #46 sebelum perubahan Bulk Preview. Perubahan Bulk Preview, presentasi Format K7, dan alignment registry placeholder master v7 mendapat focused verification lokal tetapi belum full CI; browser/PDF aktual tetap RVR. Aplikasi belum boleh disebut final release-ready karena generated-document real-data QA, browser/operator QA, Office/PDF visual fidelity, dan installed-runtime verification masih terpisah dari deterministic CI.

## Template master v7 — registry placeholder alignment 2026-10-21

Status: **SOURCE UPDATED / FOCUSED VERIFICATION PASS / OFFICE VISUAL QA RVR**.

Registry `SpjDocumentTypeRegistry` dan katalog/resolver `SpjTemplateService`
kini menerima marker yang sudah digunakan pada sheet canonical master
`MASTER-TEMPLATE-SPJ v7_SD.xlsx` tanpa mengubah workbook sumber. Marker tanggal
tertulis BAP/BAST (`HARI_*`, `TANGGAL_*_HURUP`, `BULAN_*_HURUP`,
`TAHUN_*_HURUP`) diisi dari tanggal berita acara terkait. Marker existing
lainnya dideklarasikan per sheet sebagai optional/image; item yang tidak
terdapat pada workbook tidak lagi dipaksakan sebagai required untuk sheet
tersebut.

Evidence aktual:

```text
SpjTemplatePackageImporter::validatePackage pada master v7
  : valid=true, 0 errors, 0 warnings
Focused regression lima file template
  : 38 passed
vendor/bin/pint --dirty --format agent
  : passed
```

Validasi paket tersebut memeriksa nama sheet dan kontrak marker, bukan visual
Excel/LibreOffice, hasil cetak, atau data nyata; pemeriksaan Office/PDF tetap
RVR. Perubahan source ini juga belum tercakup full CI setelah workflow run #46.

## XLSX gradient fill pada pembacaan dan ekspor PDF — 2026-10-21

Status: **READER STYLE PRESERVATION / EXCEL COM ROUTE IMPLEMENTED / EXCEL COM END-TO-END VERIFIED / FOCUSED REGRESSION PASS / WORKER PACKAGE PDF RVR**.

`SpjTemplateService` kini menambahkan `type="linear"` yang tidak tertulis pada
`gradientFill` OOXML dalam salinan XLSX sementara sebelum PhpSpreadsheet
membaca template. Workbook sumber tidak dimodifikasi. Pembandingan pada
`MASTER-TEMPLATE-SPJ v7_SD.xlsx` menunjukkan PhpSpreadsheet sebelumnya
membaca empat fill gradient Invoice sebagai `none`; setelah normalisasi fill
terbaca dan bertahan dalam round-trip XLSX.

Batas renderer terverifikasi secara lokal: PDF native Microsoft Excel
mempertahankan gradient Invoice, sedangkan LibreOffice Calc 26.2 meratakannya
menjadi warna solid. PDF paket yang diberikan dibuat oleh LibreOffice Calc.
HTML preview dan fallback Dompdf juga belum memiliki jaminan gradient.

Prototype ekspor read-only dengan Microsoft Excel 16.0 COM pada master template
mempertahankan gradient Invoice. PDF Excel dan LibreOffice sama-sama memiliki
13 halaman dengan urutan/ukuran kertas yang cocok; ukuran A4 berbeda maksimum
0,1 pt. Dua pita gradient Invoice pada PDF Excel terenkode sebagai JPEG
674x53 dan 678x53 dengan masing-masing 157 dan 160 warna unik, membentuk
transisi kuning ke krem. File template sumber tidak berubah.

`SpjExcelComPdfRenderer` kini menyediakan jalur XLSX native berbasis PowerShell
dan Excel COM. Pilihan konfigurasi `SPJ_XLSX_PDF_RENDERER` adalah `libreoffice`
(default, menjaga perilaku lama), `auto`, atau `excel_com`. Jalur Excel membuka
workbook read-only, menonaktifkan macro dan update link, menserialisasi akses
melalui lock worker, membatasi waktu proses, serta mengembalikan error secara
eksplisit jika mode `excel_com` gagal atau tidak tersedia. Pengujian seleksi
renderer dan kegagalan eksplisit lulus dalam focused suite 10 test.

Mesin pengembangan kini mengatur `SPJ_XLSX_PDF_RENDERER=auto` dan Excel COM
terdaftar (Microsoft Excel 2024). Konversi XLSX berisi `gradientFill` ke PDF
diverifikasi end-to-end: PDF dihasilkan oleh Microsoft Excel (Producer:
"Microsoft Excel 2024"), bukan LibreOffice, sehingga gradient cell dipertahankan.

Belum ada verifikasi end-to-end melalui aplikasi di akun service worker khusus,
XLSX paket terisi, concurrency antarmesin, atau pemulihan proses Excel yang
timeout. Deploy yang menginginkan gradient harus mengatur
`SPJ_XLSX_PDF_RENDERER=auto` (atau `excel_com`) pada worker Windows khusus
berlisensi Office. Sampai PDF paket aplikasi dibuat dan diperiksa pada worker
tersebut, hasil gradient/pagination paket tetap RVR; konfigurasi default
LibreOffice tetap meratakan gradient.

---

## Livewire / TALL migration — Phase 1 + Phase 2

### Phase 1 — mutation boundary audit

Status: **SOURCE AUDIT COMPLETE**.

Audit seluruh `app/Livewire/` menemukan 27 component dan mengklasifikasikan read-only/UI-state, context mutation, serta mutation sensitif. Detail matriks berada di `LIVEWIRE_MIGRATION_PLAN.md`.

### Phase 2 — authorization hardening

Status: **IMPLEMENTED + REGRESSION PASS + FULL CODE GATE PASS / BROWSER RUNTIME RVR**.

Source hardening:

```text
3c7be408f5a93795a597878b79f975373df24412
fix: harden Livewire mutation authorization
```

Critical-suite integration:

```text
701c73644b7dcf9d8aa710a842f28b2dad9a62d5
test: gate Livewire mutation authorization as critical
```

Boundary yang sudah ditutup:

- `UserManagement::{createUser,updateUser,deleteUser}` → ADMIN-only;
- `SchoolMaster::createSchool` → ADMIN-only;
- `DatabaseMaintenance::run` → ADMIN-only;
- `DatabaseResetForm::resetDatabase` → ADMIN + active-school match + exact confirmation;
- `DatabaseSchoolList::{activate,migrate}` → ADMIN-only;
- `DocumentStorageSettings::save` → OPERATOR/ADMIN sebelum reuse;
- `SchoolSelector::selectSchool` mempertahankan guard admin/own-school;
- `YearSelector::selectYear` tetap accepted context mutation.

`LivewireMutationAuthorizationTest` berada di SPJ Critical dan tetap tercakup oleh green SPJ Critical gate PR #486 serta run #46. Rule arsitektur tetap: mutation Livewire sensitif harus authorize pada request action/policy/persistent mechanism yang benar-benar berlaku, bukan hanya mengandalkan route GET halaman awal.

Status area yang dimigrasikan:

- Transaksi: `TransactionsTable` untuk daftar dan `TransactionDetailWorkspace` untuk detail, filter/read/write state Livewire dengan mutasi tetap melalui service domain;
- RKAS: `RkasBudgetWorkspace` + `RkasBudgetFilter` read-only; tabel hierarki dan ringkasan berada di dalam workspace Livewire;
- SPJ Persiapan/Paket/Laporan/Monitoring: Livewire filters/lists + SPA tab navigation; detail Paket mutation-heavy tetap server-rendered;
- Pajak: `TaxFilter` read-only;
- Pegawai: `EmployeeDirectory` read-only;
- Referensi: `ReferenceDirectory` read-only katalog rekening, acuan harga, dan program/kegiatan ARKAS via Livewire 3 (implemented 2026-10-21);
- Data Sinkronisasi: `SyncedDataNavigation` UI-state/read-only;
- Database Aktif: read-only panels + role-hardened mutation components;
- User/Master Sekolah: role-hardened mutation components;
- Penyimpanan Dokumen: dormant component sudah OPERATOR/ADMIN-hardened sebelum reuse.

Browser/operator behavior tetap RVR sampai `GUI_RUNTIME_QA.md` dijalankan pada runtime aktual.

---

## Prioritas kerja aktif

P0 integration/dependency repair dan Phase 2 authorization sudah selesai. Prioritas berikutnya:

1. **Generated-document real-data/operator QA** untuk Paket nyata yang tersedia;
2. **browser/operator QA desktop-laptop** berdasarkan `GUI_RUNTIME_QA.md`, khususnya repeated `Livewire.navigate`, SPA tab SPJ, modal preview, pagination, dropdown, dan filter URL state;
3. **Office/PDF visual-output QA** untuk individual template, master terbaru, XLSX/PDF hasil generate, print area/page break/header/footer;
4. lanjutkan JASA_LAINNYA multi-penerima dan PEMELIHARAAN bahan+upah pada output nyata bila ditemukan mismatch;
5. setelah operator/runtime flow stabil, baru pertimbangkan kandidat migrasi Livewire read-only berikutnya seperti Rekonsiliasi.

---

## Open verification / release blockers

Code/dependency integration gate **bukan lagi blocker**. Blocker/verifikasi tersisa:

- generated-document real-data per kategori masih RVR/active;
- individual template/master template Office visual QA masih RVR;
- preview HTML/template nyata pada browser aktual masih RVR;
- browser/operator desktop-laptop QA masih RVR;
- official-template print/layout/output QA masih RVR;
- installed-runtime checks masih DEFERRED;
- mobile/tablet runtime QA tetap RVR/non-blocker untuk target desktop-laptop.

---

## Aturan evidence dan pengembangan

1. Jangan mengubah source data agar test/audit PASS.
2. Jangan memakai deterministic fixture sebagai bukti real-data verified.
3. Jangan memakai screenshot/UI appearance sebagai pengganti backend regression.
4. Jangan menyatakan CI baru untuk commit docs-only.
5. Setiap source/runtime change setelah gate `e4ba5cf...` (workflow run #46) membutuhkan gate hijau baru sebelum menjadi canonical functional HEAD.
6. Mutation Livewire sensitif harus mempunyai authorization boundary pada action request.
7. GUI source PASS tidak sama dengan browser visual PASS.
8. Bila business rule berubah, sinkronkan `SPJ_DESIGN_DECISIONS.md` dan feature guide terkait.
9. Metadata numbering baru/berubah dimulai dari `SpjNumberingDocumentRegistry`.
10. Setelah contract inti stabil, gunakan `operator flow -> temukan bug nyata -> perbaiki -> focused regression bila perlu`.

---

## Authenticated route performance sweep + searchable-select fix 2026-09-25

Status: **FUNCTIONAL FIX PASS / SHELL RUNTIME EVIDENCE / BROWSER RUNTIME RVR**.

Perbaikan yang diterapkan:

- komponen `x-ui.searchable-select` memakai directive `@entangle(...).live` canonical ketika berada di dalam Livewire, menggantikan ekspresi string `$wire.entangle(...)` yang menghasilkan error browser `$wire is not defined` pada tab Paket SPJ;
- import `DB` ganda pada model transaksi dibersihkan sehingga bootstrap route transaksi tidak lagi berhenti pada fatal error duplicate import.

Evidence aktual:

- 38 route GET statis authenticated diuji dari shell; 34 HTTP 200, 3 redirect normal, dan route `/setup` expected 404 karena user sudah ada;
- route inti authenticated setelah perbaikan: `/` rata-rata 1,43 detik, `/spj` 141 ms, `/transaksi` 1,77 detik, dan `/penganggaran-rkas` 342 ms pada tiga request sequential per route;
- route GET statis paling lambat pada sweep: template dokumen 5,65 detik, importer 5,02 detik, SPJ 4,80 detik, transaksi 4,23 detik, database manager 3,78 detik, dan dashboard 3,35 detik;
- Blade cache berhasil, Vite build berhasil 3,30 detik, dan focused regression 30 test / 341 assertion lulus;
- `git diff --check` bersih.

Route dinamis yang memerlukan ID nyata dan route mutasi POST/PUT/DELETE tidak dijalankan pada sweep ini. Pengujian tersebut memerlukan fixture/flow khusus agar tidak mengubah data operator. Browser visual dan interaksi Livewire aktual tetap RVR sampai checklist runtime browser dijalankan.

## Query performance tahap 1 — 2026-09-25

Diagnosis: disk mentah cepat (5 query = 3 ms) dan indeks events/rekonsiliasi sudah
memadai; kelambatan `spj.index` 3–18 detik berasal dari latensi per query
sesaat (lock/WAL saat burst tulis sync; `busy_timeout=5000` membuat baca
menunggu) dikali volume query per halaman. Perbaikan:

- checkpoint WAL 4 DB sekolah + `PRAGMA wal_checkpoint(PASSIVE)` otomatis
  pasca-sync sukses (`ArkasSynchronizationServiceV2`);
- `scopeNeedsReconciliation`: agregasi event terbaru sekali (`GROUP BY`) lalu
  di-join, bukan subquery `MAX` per baris — hasil identik (dikunci test);
- kolom generated + indeks: `sx_id_anggaran` pada rapbs mirror (snapshot
  memfilter `ID_ANGGARAN` di database), `sx_satuan`/`sx_harga_barang`/
  `sx_batas_atas` + indeks komposit `(sx_tahun, sx_nama_barang, sx_satuan)`
  pada acuan harga pusat (GROUP BY 68 ribu baris 127 ms → 72 ms, INDEX SEARCH);
- temuan sampingan: migrasi lookup 150449 tercatat jalan padahal tabel referensi
  dibuat runtime sesudahnya sehingga kolomnya tak pernah terpasang; migrasi
  baru melengkapi yang hilang (guard `hasTable`/`hasColumn`).

Evidence aktual: scope rewrite ekuivalen pada salinan DB nyata (45 = 45);
`TransactionNeedsReconciliationScopeTest` 4/4, `ReferenceModuleTest` 6/6,
suite rekonsiliasi/budget terkait hijau individual. Browser/runtime tetap RVR.

Hierarki RKAS memprioritaskan relasi `arkas_mirror_rapbs.ID_REF_KODE` ke `arkas_mirror_ref_kode.ID_REF_KODE`; kode dan nama kegiatan diambil dari referensi tersebut, sedangkan `KODE_PROGRAM`, `NAMA_PROGRAM`, `KODE_SUB_PROGRAM`, dan `NAMA_SUB_PROGRAM` diambil dari payload RAPBS lalu memakai referensi parent sebagai fallback. `ID_LEVEL_KODE` ikut dibawa sebagai metadata level referensi.

Filter periode RKAS mirror sekarang menormalisasi `ID_PERIODE` melalui `arkas_mirror_ref_periode` terlebih dahulu. Nama/metadata bulan, triwulan, dan semester dari referensi menjadi dasar agregasi pagu, volume, realisasi, serta jumlah opsi filter; fallback numerik hanya digunakan bila referensi periode belum tersedia.
