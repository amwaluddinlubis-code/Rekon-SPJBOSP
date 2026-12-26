# SiPLah — Status Core dan Verifikasi Output

Status: **FUNCTIONAL CORE PASS / GENERATED-DOCUMENT E2E + OFFICIAL-TEMPLATE OUTPUT RVR; INTEGRASI SIPLAH MVP TERIMPLEMENTASI (FOCUSED TEST PASS, REAL-ACCOUNT RVR)**

Terakhir diperbarui: **2026-12-25**

> Nama file ini dipertahankan untuk kompatibilitas dokumentasi lama. Isi dokumen tidak lagi menggambarkan SiPLah sebagai MVP yang baru dibangun.

SiPLah adalah **procurement/payment channel**, bukan kategori SPJ. Core policy, persistence, requirement mapping, dan placeholder SiPLah sudah mempunyai regression deterministic. Pekerjaan aktif sekarang adalah generated-document E2E, official-template QA, real-data verification, dan browser flow.

## 1. Prinsip domain

Kategori SPJ tetap:

```text
BARANG
KONSUMSI
PEMELIHARAAN
JASA_LAINNYA
SPPD
HONOR_PEGAWAI
```

Contoh canonical:

```text
spj_category   = BARANG
payment_method = siplah
is_siplah      = true
```

Tidak ada kategori `SIPLAH`, lifecycle khusus SiPLah, atau numbering khusus SiPLah.

## 2. Core yang sudah FUNCTIONAL PASS

Regression aktif membuktikan:

- metadata SiPLah dapat disimpan tanpa mengubah kategori canonical;
- `payment_method=siplah` dan source flag dapat dikenali oleh procurement policy;
- Paket SiPLah tetap memakai lifecycle Paket SPJ normal;
- nomor pesanan marketplace `siplah_order_number` berbeda dari nomor Surat Pesanan internal;
- placeholder SiPLah memiliki mapping tersendiri;
- BARANG SiPLah tidak dipaksa memenuhi internal purchase-order requirement yang tidak applicable;
- incomplete metadata SiPLah tidak menambahkan READY blocker yang tidak mempunyai dasar aturan;
- policy dokumen marketplace mempunyai regression khusus;
- pemetaan template Paket berdasarkan `is_siplah` mempunyai regression khusus;
- preview/download tetap tidak boleh menerbitkan nomor secara diam-diam.

Bukti regression utama:

```text
tests/Feature/SiplahPurchaseMvpTest.php
tests/Feature/SiplahMarketplaceDocumentPolicyTest.php
tests/Feature/DocumentTemplateSiplahMappingTest.php
```

Ketiganya merupakan bagian dari source/test yang tercakup pada functional gate branch aktif.

## 3. Field dan ownership

Field utama yang digunakan antara lain:

```text
payment_method
is_siplah
siplah_order_number
vendor_name
vendor_owner
vendor_npwp
invoice_number
invoice_date
invoice_status
payment_reference
receipt_recipient_name
siplah_marketplace
siplah_transaction_id
siplah_merchant_address
siplah_dq_passed
```

Ownership tetap mengikuti kontrak aplikasi:

- ARKAS/BKU = source readonly;
- operator/manual field = overlay;
- Detail Transaksi tidak menjadi workspace input SiPLah;
- mutation kategori/payment/vendor/procurement dilakukan di Paket SPJ;
- safe sync tidak boleh menimpa overlay manual tanpa rule eksplisit.

## 4. Surat Pesanan internal vs marketplace

Untuk transaksi SiPLah:

- nomor marketplace menggunakan `siplah_order_number`;
- invoice/payment reference/vendor menggunakan field SiPLah yang relevan;
- nomor Surat Pesanan internal bukan nomor marketplace;
- internal purchase-order requirement yang tidak applicable tidak boleh menjadi blocker.

Pemetaan generated-document pada Paket SPJ tetap dimulai dari kategori canonical `BARANG`, lalu difilter oleh flag persisted `is_siplah` transaksi dan mapping `document_templates.is_siplah`:

- `document_templates.is_siplah = NULL` berarti template berlaku pada SiPLah dan Non-SiPLah;
- `document_templates.is_siplah = true` berarti template hanya berlaku pada Paket SiPLah;
- `document_templates.is_siplah = false` berarti template hanya berlaku pada Paket Non-SiPLah;
- template tetap harus aktif dan mapping kategorinya harus cocok;
- `SPJ_COVER`, `SPJ_CHECKLIST`, `KUITANSI_A2`, dan dokumen lain dapat tetap shared dengan nilai `NULL`;
- `SURAT_PESANAN`, `BAP`, dan `BAST` memiliki default `is_siplah=false`, sehingga tidak masuk Paket ketika transaksi mempunyai `is_siplah=true`;
- pemetaan Paket tidak menginfer nilai `is_siplah` dari `payment_method`; sinkronisasi/normalisasi field tetap menjadi tanggung jawab boundary yang memiliki data tersebut.

Untuk Non-SiPLah, Surat Pesanan internal, BA Pemeriksaan, dan BAST tetap mengikuti mapping kategori dan document requirement aplikasi bila applicable.

Import workbook master memberi default Non-SiPlah pada `SURAT_PESANAN`, `BAP`, dan `BAST` yang baru dibuat. Jika import mengganti template yang sudah ada, mapping `is_siplah` yang telah diatur operator dipertahankan.

## 5. Placeholder SiPLah

Placeholder aktif mencakup identifier seperti:

```text
SIPLAH_NOMOR_PESANAN
SIPLAH_PENYEDIA
SIPLAH_NOMOR_INVOICE
SIPLAH_TANGGAL_INVOICE
SIPLAH_REFERENSI_BAYAR
SIPLAH_MARKETPLACE
SIPLAH_TRANSACTION_ID
SIPLAH_ALAMAT_PENYEDIA
SIPLAH_NPWP_PENYEDIA
SIPLAH_STATUS_DQ
SIPLAH_STATUS_MAPPING
```

`NOMOR_PESANAN` internal dan `SIPLAH_NOMOR_PESANAN` marketplace tidak boleh dipertukarkan.

## 6. UI aktif

### Detail Transaksi

Hanya source/context + `item_description` editable. Tidak ada editor SiPLah di sini.

### Paket SPJ

Pada BARANG, kontrol konteks dapat menampilkan:

```text
Kategori SPJ | ○ SiPLah  ○ Non SiPLah
```

Kontrol tersebut bukan domain field baru. Kedua radio adalah satu group dan mutually-exclusive, hanya ditampilkan pada kategori BARANG, dan bersifat UI-only: hanya show/hide section pengadaan (SiPLah vs internal), nilainya tidak disimpan dan tidak pernah menulis `payment_method`. Status awal radio diturunkan dari `payment_method`/`is_siplah`. Bila source authoritative mengunci transaksi sebagai SiPLah, UI biasa tidak boleh membaliknya tanpa rule yang sah; Non SiPLah dapat disabled.

SiPLah dilarang di luar BARANG: KONSUMSI, PEMELIHARAAN, JASA_LAINNYA, SPPD, dan HONOR_PEGAWAI tidak mengenal channel SiPLah; `payment_method = siplah` pada kategori tersebut adalah data tidak valid.

### Pengaturan → Template Dokumen

Setiap template mempunyai pemetaan **Channel Paket SPJ** yang dapat diatur saat upload/ganti satu template maupun pada tabel **Template yang Tersedia**:

```text
Semua channel   -> document_templates.is_siplah = NULL
SiPlah saja     -> document_templates.is_siplah = true
Non-SiPlah saja -> document_templates.is_siplah = false
```

Pilihan ini berdampingan dengan mapping kategori SPJ dan status aktif. Selector Paket menggunakan kombinasi:

```text
is_active
+ applicable_categories
+ document_templates.is_siplah
+ transaction.is_siplah
```

Dengan demikian pemetaan SiPlah bukan lagi hard-code di selector dan dapat dikelola dari halaman pengaturan template tanpa membuat kategori `SIPLAH` baru.

## 7. Pekerjaan yang masih RVR / aktif

Pekerjaan tersisa bukan membangun ulang core SiPLah, tetapi membuktikan output dan runtime nyata:

- [ ] generated-document E2E dengan transaksi SiPLah nyata/representatif;
- [ ] official-template Word/Excel/PDF mengambil field SiPLah yang benar;
- [ ] print area/page break/header/footer/tabel dinamis pada template resmi;
- [ ] browser flow source → transaksi → Paket → output tanpa side effect numbering;
- [ ] reload/category switching/payment-method consistency, termasuk radio SiPLah/Non SiPLah yang tetap UI-only dan tidak menulis `payment_method`;
- [ ] verifikasi ownership field source vs operator pada data sekolah nyata;
- [ ] safe sync mempertahankan overlay SiPLah manual sesuai kontrak.

## 8. Di luar scope aktif

- menulis/mengubah data langsung ke marketplace SiPLah (pull bersifat baca-saja);
- SSO/Casdoor tiruan, scraping portal, atau bypass CAPTCHA/access control;
- menyimpan/mengumpulkan kata sandi, OTP, atau seed autentikator SiPLah;
- sinkronisasi marketplace dua arah atau pembuatan otomatis transaksi/BKU dari pesanan;
- kategori `SIPLAH`;
- numbering/lifecycle khusus SiPLah.

## 8a. Integrasi SiPLah Toko Ladang — MVP (2026-12-25)

Integrasi berikut sudah diimplementasikan dan terverifikasi lewat focused regression test; verifikasi akun nyata masih RVR.

### Alur yang disetujui

1. Jalan utama adalah **pairing terbalik**: operator/administrator menjalankan helper lokal tanpa kode,
   `ARKASBridge.exe --command siplah-login --server "<url-aplikasi>"`, login di jendela resmi, lalu helper menampilkan kode pendek 8 karakter (`XXXX-XXXX`, alfabet tanpa I/L/O/0/1) yang dimasukkan pengguna di halaman **Integrasi SiPLah** (`/siplah`, `POST /siplah/klaim`) untuk mengklaim sesi. Kode hanya lahir sesudah login selesai (TTL default 10 menit sejak tampil), hash SHA-256-nya disimpan di `siplah_pending_sessions` bersama cookie terenkripsi dan hash claim token untuk polling status helper; klaim mengikat sesi ke pengguna aplikasi yang sedang login dan menghapus cookie pending. Cara lama tetap tersedia sebagai cadangan: membuat kode penghubung sekali pakai dari aplikasi lalu menjalankan helper dengan `--code "<kode>"`.
2. Helper WebView2 (`bridge/src/ARKASBridge/SiplahLoginForm.cs`, target `net10.0-windows`) membuka halaman login resmi `https://siplah.tokoladang.co.id/login`. Pengguna mengisi kredensial/OTP/kode autentikator hanya di halaman resmi SiPLah. Helper tidak membaca form atau menyimpan kredensial; ia hanya memantau `CoreWebView2.CookieManager` untuk dua cookie allowlist (`api_siplah_session`, `XSRF-TOKEN`) pada domain `tokoladang.co.id` dan mengirim JSON ke `POST /siplah/helper/pending` (pairing terbalik) atau `POST /siplah/helper/session` (cara lama berkode). Helper hanya mengirim ulang saat nilai cookie allowlist berubah atau setelah jeda retry 8 detik (20 detik atau `Retry-After` saat 429) agar tidak menghabiskan throttle 10/menit; timeout HTTP helper 60 detik.
3. Endpoint helper (tanpa auth sesi, dikecualikan CSRF, throttle 10/menit) memvalidasi pairing code, cookie allowlist, dan memverifikasi `GET /buyer/profile` ke API resmi. Bila berhasil, cookie disimpan terenkripsi (`encrypted:array`) pada `siplah_sessions` per pengguna dan kode dikonsumsi. Bila belum login (401), kode tidak dikonsumsi dan helper mencoba lagi.
4. Server memakai `SiplahApiClient` dengan cookie tersimpan (`Cookie` + `X-XSRF-TOKEN` = `urldecode(XSRF-TOKEN)`), tanpa redirect; setiap request juga menyertakan `Origin` dan `Referer` portal (`https://siplah.tokoladang.co.id`), karena tanpa keduanya API pembeli membalas 401 meski cookie valid; 419 memicu refresh `/public/csrf-cookie` lalu retry sekali; 401/419/3xx menandai sesi `EXPIRED` dan menghapus cookie. Cookie tidak pernah dikirim ke browser.
5. **Tarik Pesanan** (`POST /siplah/tarik`) memanggil `GET /buyer/orders` (filter `q`, `status`, `date_from`, `date_to`, paginasi 10/halaman hingga `max_pull_pages`), menormalkan status melalui peta kunci→label, dan melakukan upsert ke `siplah_orders` per `(school_id, siplah_order_id)`. Hanya ringkasan yang diperbarui; detail yang sudah tersimpan tidak dihapus.
6. Halaman rincian memuat detail basi secara otomatis atau lewat **Segarkan Detail** (`GET /buyer/orders/{id}/details`): daftar barang (`name`, `mpid`, `quantity`, `received_quantity`, `unit_price`, `dpp`, `ppn`, `insurance_cost`, `packaging_cost`, `product_image`), merchant, invoice/pembayaran, dan tautan dokumen unggahan (`invoice_file`, `paymentFile`, `tax_invoice_file`).
7. **Dokumen SiPLah**: katalog allowlist berupa 11 dokumen generated dari nomor pesanan (`https://api-siplah.tokoladang.co.id/document/{order_no}/{slug}?user=buyer`) dan 3 dokumen unggahan (`bast-upload`, `payment-proof`, `tax-invoice`). Hanya URL https pada host allowlist yang diterima; server mengunduh dengan sesi tersimpan, memvalidasi `Content-Type` PDF/JPEG/PNG/WebP dan magic bytes, ukuran maksimum 25 MB, menyimpan di disk privat `siplah/{school}/{order}/{slug}.{ext}`, lalu menyajikan ulang dari cache (`X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`). Dokumen tersimpan tetap dapat dibuka saat sesi berakhir.
8. **Tautkan ke Transaksi** (`POST /siplah/{orderId}/tautkan`) hanya untuk transaksi pada sekolah/tahun anggaran/sumber dana aktif dan kategori `BARANG` (kategori lain ditolak). Overlay mengisi `is_siplah=true`, `payment_method=siplah`, `siplah_order_number`, `siplah_transaction_id`, `spj_category=BARANG`, marketplace/alamat/NPWP/owner vendor, invoice (`invoice_number`, `invoice_date`, `invoice_status`, `payment_reference`), `siplah_payment_date`, `siplah_dq_passed`, dan `siplah_metadata` (`siplahResponse` + `siplahOrderLink`). Item dicocokkan berdasarkan nama ternormalisasi (atau satu item↔satu item) untuk mengisi kolom `siplah_item_*` dan `siplah_item_metadata`; tidak ada baris transaksi/item baru yang dibuat dan fakta sumber ARKAS/BKU tidak diubah.

### Tabel pusat

```text
siplah_sessions        user_id unik, cookies terenkripsi (hidden), status CONNECTED/EXPIRED,
                       account_name/email, connected_at, last_used_at, last_error
siplah_pairing_codes   user_id, code_hash (SHA-256 unik), expires_at, consumed_at
siplah_pending_sessions code_hash + claim_token_hash (SHA-256 unik), cookies terenkripsi,
                       account_name/email, expires_at, claimed_at, claimed_by
siplah_orders          school_id, siplah_order_id, order_no, order_date, status_key/label,
                       merchant/marketplace, total/tax/shipping, summary, detail,
                       detail_synced_at, last_synced_at, linked_transaction_id/at/by
siplah_documents       order_id, slug, status CACHED, file_path, mime_type, file_size, fetched_at
```

### Konfigurasi (`config/spj.php` → `siplah`)

`api_base` (`SPJ_SIPLAH_API_BASE`, default `https://siplah.tokoladang.co.id/api`), `document_base` (`SPJ_SIPLAH_DOCUMENT_BASE`, default `https://api-siplah.tokoladang.co.id`), `allowed_document_hosts`, `timeout`, `max_pull_pages`, `pairing_ttl_minutes`, `pending_ttl_minutes`, `detail_refresh_minutes`.

### Route

Baca: `GET /siplah` (`siplah.index`), `GET /siplah/{orderId}` (`siplah.show`), `GET /siplah/{orderId}/dokumen/{slug}` (`siplah.documents.show`), `GET /siplah/{orderId}/paket-pdf` (`siplah.documents.bundle`, throttle 30/menit). Tulis (operator/administrator): `POST /siplah/klaim` (`siplah.claim`, pairing terbalik), `POST /siplah/hubungkan` (`siplah.connect`), `POST /siplah/putuskan` (`siplah.disconnect`), `POST /siplah/tarik` (`siplah.pull`), `POST /siplah/{orderId}/segarkan` (`siplah.refresh`), `POST /siplah/{orderId}/tautkan` (`siplah.link`). Helper: `POST /siplah/helper/pending` + `POST /siplah/helper/pending/status` (pairing terbalik) dan `POST /siplah/helper/session` (cara lama), semuanya tanpa auth sesi, CSRF-exempt, throttle 10/menit (status 60/menit untuk polling helper).

### Evidence dan RVR

- Automated: `tests/Feature/SiplahIntegrationTest.php` (15 tes, 204 assertion) PASS — pairing hash/sekali pakai/kedaluwarsa, enkripsi cookie, endpoint helper, gate peran, pull + paginasi + header cookie/XSRF, refresh XSRF, sesi kedaluwarsa, refresh detail, render halaman tanpa bocor cookie, cache dokumen + validasi MIME/magic bytes + akses offline + allowlist, isolasi sekolah, overlay tautan + penolakan kategori/konteks.
- Automated paket PDF: `tests/Feature/SiplahPdfBundleTest.php` (7 tes, 65 assertion) PASS — penggabungan berurutan, auto-fetch dokumen yang belum tersimpan dengan sesi terhubung, subset offline + flash warning, penolakan saat tidak ada dokumen, skip PDF rusak/non-PDF, isolasi sekolah + middleware, tombol halaman rincian. Regresi gabungan SiPLah: 39 tes, 376 assertion, PASS.
- Build: `php -l` bersih, `php artisan view:cache` sukses, `php artisan route:list --path=siplah` 10 route, `dotnet build` `net10.0` + `net10.0-windows` sukses, publish `win-x64` dijalankan.
- Live 2026-12-26: helper alur terbalik dengan sesi WebView2 aktif menampilkan kode pending; klaim pengguna id=1 membuat `siplah_sessions` berstatus `CONNECTED`; via sesi tersimpan `GET /buyer/profile` OK, `GET /buyer/orders` 10 pesanan, `GET /buyer/orders/{id}/details` OK, unduh PDF PO 85.823 byte dan kuitansi 82.137 byte (magic `%PDF`). Regresi 4 suite SiPLah: 42 tes, 429 assertion, PASS.
- RVR: penggabungan paket PDF dari unduhan nyata via endpoint aplikasi dan QA browser. Lihat `CURRENT_PROGRESS.md` untuk status terbaru.

## 8b. Paket PDF dokumen SiPLah (2026-12-25)

Setiap pesanan SiPLah dapat diunduh sebagai satu berkas PDF gabungan lewat tombol **Unduh Paket PDF** di halaman rincian pesanan (`GET /siplah/{orderId}/paket-pdf`, `siplah.documents.bundle`, middleware baca `auth + active-school + active-year + spj-active-context`, throttle 30/menit).

- Urutan tetap: **Kuitansi** (`kuitansi`), **Invoice** (`invoice`), **BAST** (`bast`), **Gambar BAST** (`bast-image`), **Surat Hasil Pemeriksaan** (`shp`), lalu **Surat Pesanan** (`po`).
- Sumber: cache privat SPJ-BOSP lebih dulu; dokumen yang belum tersimpan diambil dari SiPLah melalui `SiplahDocumentService::ensureCached()` (allowlist URL/host + validasi MIME/magic bytes yang sama) hanya bila sesi pengguna masih terhubung. Bila sesi tidak terhubung, dokumen yang sudah tersimpan tetap digabung.
- Sebagian tersedia: PDF tetap dibuat dari dokumen yang tersedia; dokumen yang dilewati (belum tersimpan, gagal diambil, bukan PDF, PDF rusak, atau melewati batas total 50 MB) dilaporkan lewat flash warning. Bila tidak ada satu pun dokumen yang bisa digabung, pengguna dikembalikan ke halaman rincian dengan flash error.
- Implementasi: `App\Services\Siplah\SiplahPdfBundleService` memakai `setasign/fpdi` 2.6.12 + `setasign/fpdf` 1.9.0 (ditambahkan ke `composer.json`/`composer.lock`) untuk mengimpor halaman PDF asli sesuai ukuran/orientasi masing-masing tanpa mengubah berkas sumber. Respons: `Content-Type: application/pdf`, `Content-Disposition: attachment; filename="SIPLah-{order_no}-paket-dokumen.pdf"`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`.
- Isolasi sekolah tetap berlaku: pesanan sekolah lain → 404; tidak ada cookie/sesi di respons.

## 9. Definition of Done untuk penutupan P1 SiPLah

SiPLah dapat dianggap selesai untuk target release saat:

- core policy tetap regression green;
- real/representative SiPLah package menghasilkan dokumen yang benar;
- placeholder dan requirement official template tervalidasi;
- browser flow tidak menghasilkan mutation/numbering tak terduga;
- safe sync tidak merusak overlay;
- hasil output lolos visual/runtime verification pada viewer target.

Status release final tetap mengikuti `CURRENT_PROGRESS.md` dan `DEVELOPMENT_ROADMAP.md`.
