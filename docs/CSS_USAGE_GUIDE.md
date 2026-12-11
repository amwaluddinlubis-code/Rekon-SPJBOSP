# Kamus Penggunaan CSS Aplikasi SPJ

Terakhir diverifikasi: **2026-11-28** (perapian CSS Tahap 6 — seluruh klaim faktual dicocokkan ulang ke berkas sumber)

Dokumen ini adalah contract praktis CSS branch aktif `main` di repository mirror `raw-rkas`. Gunakan bersama `GUI_STANDARDIZATION.md`.

---

## 1. Prinsip utama

1. Jangan hard-code warna utama pada elemen yang harus mengikuti tema.
2. Gunakan token CSS `var(--...)` untuk surface, border, foreground, accent, hover, radius, shadow, focus, dan density.
3. Gunakan primitive/class `ui-*` sebelum membuat class baru.
4. Tailwind tetap dipakai terutama untuk layout, spacing, ukuran, grid, flex, responsive, overflow, truncate.
5. Semantic success/warning/danger/status boleh berbeda, tetapi surface harus tetap nyaman di light/dark/theme berwarna.
6. CSS fitur harus scoped.
7. CSS tidak di-import dari feature/runtime JavaScript. Semua CSS masuk melalui `app.css` → `theme-system.css`.

---

## 2. Entry point dan cascade

`resources/css/app.css`:

```css
@import './app-base.css';
@import './human-ui.css';
@import './forms-standardization.css';
@import './theme-system.css';
```

Bagian akhir `theme-system.css` saat ini:

```text
...
theme-accessibility.css
arkas-theme-profiles.css
apple-theme-profiles.css
sidebar-toggle-fix.css
dark-form-controls.css
spj-package-theme-fix.css
spj-package-document-placement.css
view-theme-hardening.css
semantic-status-colors.css
minimum-font-size.css
auth-login-standardization.css
public-context-standardization.css
top-progress.css
header-button-unification.css
```

Urutan ini disengaja. `view-theme-hardening.css` adalah safety layer global terakhir untuk **warna non-semantik** pada authenticated application views. `semantic-status-colors.css` adalah satu-satunya exception setelahnya dan hanya mengembalikan identitas warna status workflow canonical agar `READY`, `NUMBERED`, `PRINTED`, dan status sejenis tetap mudah dibedakan. Keduanya tidak mengubah business rule atau markup domain.

Lapisan paling akhir dalam cascade adalah **`header-button-unification.css`**. Berkas tersebut memuat keputusan desain 2026-09-27 yang menyamakan permukaan header terang dan tombol primary accent-wash lintas profil tema, jadi **tidak boleh** dikembalikan ke varian gelap/solid per tema tanpa keputusan desain baru. Sumber kebenaran urutan cascade adalah `resources/css/theme-system.css`; jangan menebak dari daftar di dokumen ini.

Authenticated shell menandai `<main>` dengan `data-page` dan `data-route`. Gunakan marker ini untuk pengecualian layout yang benar-benar page-specific. Kontrak shell seperti topbar, sidebar, typography, control, dan responsive chrome harus memakai selector parent global (`main[data-page]` atau `.app-*`), bukan `:has()` berbasis href/action.

Migrasi aktif: dashboard dan workspace SPJ sudah memakai `main[data-page="dashboard"]` / `main[data-page="spj"]` untuk boundary route. `:has()` yang tersisa pada area tersebut hanya boleh menemukan struktur internal seperti panel, tabel, atau quarter block; jangan gunakan untuk mendeteksi halaman.

Boundary yang sudah dimigrasikan berikutnya: `main[data-page="database"]`, `main[data-page="documents"]`, dan `main[data-page="transactions"]`. `synced-data` tidak menerima selector transaksi lama karena pola href `/data-sinkron/bku` ternyata dimiliki daftar transaksi; page marker mencegah salah-scope semacam ini.

---

## 3. Token canonical

### Surface

```css
var(--ui-surface-base)
var(--ui-surface-soft)
var(--ui-surface-muted)
var(--ui-component-surface)
var(--ui-component-surface-soft)
```

### Border

```css
var(--ui-line)
var(--ui-line-strong)
var(--ui-component-border)
var(--ui-component-border-strong)
```

### Foreground

```css
var(--ui-fg)
var(--ui-fg-strong)
var(--ui-fg-muted)
var(--ui-component-text)
var(--ui-component-text-strong)
var(--ui-component-text-muted)
var(--ui-component-placeholder)
```

### Theme accent/action

```css
var(--theme-accent)
var(--theme-accent-soft)
var(--theme-accent-strong)
var(--theme-content-accent)
var(--theme-action-bg)
var(--theme-action-fg)
var(--theme-action-hover-bg)
var(--theme-action-hover-fg)
```

> **Status definisi hover token (diperbarui 2026-11-28).** Sejak perapian CSS
> Tahap 1, `--theme-action-hover-bg` dan `--theme-action-hover-fg` **punya
> definisi global** di `:root` pada `theme-accessibility.css` (pemilik
> `--theme-action-bg/fg`): `--theme-action-hover-bg: var(--theme-accent-strong)`
> dan `--theme-action-hover-fg: var(--theme-action-fg)`. Profil
> `arkas-theme-profiles.css` dan `apple-theme-profiles.css` tetap menimpa
> keduanya pada `html[data-theme='...']` (spesifisitas lebih tinggi), jadi
> nilai profil itu tidak berubah. Consumer tidak perlu lagi menulis fallback;
> fallback yang tersisa hanya di `view-theme-hardening.css` (lapisan yang
> dilindungi, tidak diubah).

### Radius, shadow, density

```css
var(--profile-card-radius)
var(--profile-control-radius)
var(--profile-header-radius)
var(--profile-card-shadow)
var(--profile-floating-shadow)
var(--profile-control-height)
var(--profile-content-padding)
var(--profile-section-gap)
```

> **Nilai kanonik non-warna (perapian CSS Tahap 2, 2026-11-28).** Satu nilai
> per peran, didefinisikan satu kali di berkas pemiliknya:
> radius kontrol `--profile-control-radius: 999px` (pil, seragam untuk semua
> tema sejak keputusan 2026-11-28 — varian `html[data-ui-radius=...]` tidak
> lagi mengubah radius kontrol/kartu/header; atributnya tetap dipasang JS
> tetapi tidak berpengaruh pada radius), radius kartu
> `--profile-card-radius: 1rem`, radius header `--profile-header-radius: 1rem`
> (semua di `theme-profiles.css`). **Textarea dikecualikan dari radius
> pil** (2026-12-11): radiusnya
> `min(var(--profile-control-radius), var(--profile-card-radius))` —
> 999px pada kotak multi-baris membuat sudutnya membulat berlebihan;
> aturan di `theme-profile-components.css` (+ pengecualian yang sama
> pada aturan radius Apple di `apple-theme-profiles.css`). Tinggi kontrol
> `--profile-control-height: 35px` (`theme-profiles.css` — seragam 35px
> untuk semua tema dan density sejak keputusan pengguna 2026-11-28 sesudah
> pengukuran browser: kontrol Rekon 40–45px terasa lebih tinggi dari
> PBJ-REVIT ±33–38px; density tidak lagi mengubah tinggi kontrol, hanya
> gap/padding header/konten/tabel; `--profile-form-control-height` juga
> 35px; kontrol satu baris memakai `height` tetap setara token +
> `line-height: 1.25rem` eksplisit agar tinggi render deterministik tepat
> 35px — `min-height` saja membiarkan konten (line-height warisan 1.5 +
> padding rem) melampaui lantai bila ukuran font root browser membesar,
> temuan ukur ulang 2026-11-28; pengecualian: `.ui-btn` dan `.btn`
> memakai `max-height` setara token, bukan `height`, agar tombol kompak
> dalam tabel data (`!min-h-0`) tetap lebih pendek dari 35px). Pola
> deterministik yang sama berlaku untuk seluruh keluarga kontrol satu
> baris: `.ui-input`/`.select`/`.ui-select`, trigger/pencarian/item
> option searchable-select, `.context-dropdown-*`, tombol segmen
> `.ui-segment-group > button/a`, `.ui-tab`, `.ui-action-menu-item`,
> tombol paginasi (`.ui-pagination`, `.ui-pagination-control`,
> `.app-table-pagination`), chrome header (`.app-topbar-menu`,
> `.app-topbar-select`, `#theme-select`, `.app-runtime-badge`),
> `.dashboard-priority-action`, item menu sidebar `.app-nav`
> (`human-ui.css`; keputusan pengguna 2026-11-28 menggantikan
> `min-height: 2.65rem` ±42px; bayangan `.app-nav-active` berupa
> bayangan inset `inset 0 0 0 1px` agar jejak visual pil aktif tepat
> seukuran kotak 35px — bayangan luar (`0 8px 18px`, lalu `0 2px 6px`)
> melukis gradasi ±5px di luar kotak sehingga pil aktif tampak ±40px
> pada ukur piksel browser walau kotaknya sudah tepat 35px), serta fallback legacy
> (`input.form-control`/`select.form-select` dan input/select generik
> di `forms-standardization.css` — textarea dikecualikan); tab utama
> SPJ (`#spj-main-tabs .ui-tab`) dan tab paket
> (`[data-package-tab]`, 3.25rem) mempertahankan tinggi desainnya
> sendiri. Keluarga kontrol baru wajib mengikuti pola ini, bukan
> `min-height` saja; skala huruf
> `--ui-font-*` di `minimum-font-size.css` (body .875rem, label .8125rem,
> caption .75rem, heading 1rem, page-title 1.5rem, minimum .75rem); jenis
> huruf tunggal `--font-sans` = Instrument Sans (`app-base.css` `@theme`) —
> override SF Pro pada profil Apple dan `Inter` pada konteks publik sudah
> dihapus. Nama lama `--ui-control-height`, `--ui-control-radius`,
> `--ui-radius`, `--ui-shadow`, `--ui-shadow-hover`, dan
> `--profile-sidebar-item-radius` kini **alias** ke token kanonik di atas;
> jangan beri nilai literal baru pada nama-nama itu. Definisi kanonik
> seluruh token `--profile-*` (termasuk `--profile-surface-*`,
> `--profile-header-padding-*`, `--profile-content-padding`,
> `--profile-sidebar-*`, `--profile-table-head-*`,
> `--profile-table-hover-mix`, `--profile-toolbar-*`) hanya ada di
> `theme-profiles.css`; `theme-profile-components.css` hanya mengonsumsi.
> Dua pengecualian ter-scope yang disengaja (terverifikasi 2026-11-28):
> geometri workspace di `spj-workspace-standardization.css`
> (`main[data-page="spj"] .spj-semantic-workspace`:
> `--profile-card-radius: .75rem`, `--profile-content-padding: 1.25rem`,
> `--profile-header-padding-x/y: 1.25rem` — bukan token density) dan
> override kontras di `theme-accessibility.css`
> (`@media (prefers-contrast: more)`: `--profile-card-shadow: none`).
> Definisi `--profile-*` baru di luar ketiga tempat itu tidak diperbolehkan.
>
> **Pengecualian panel + item option dropdown (koreksi pengguna 2026-11-28).**
> Select dan trigger dropdown-nya **tetap pil 999px**, tetapi **panel daftar**
> yang terbuka memakai radius kartu `var(--profile-card-radius)` (1rem) —
> `.ui-searchable-select-menu` (termasuk menu portal enhancer
> `daisy-select-dropdown.js`) dan `.context-dropdown-menu`; radius pil pada
> panel membentuk oval raksasa yang memotong label (temuan uji browser
> 2026-11-28 pada pemilih tema). Item option di dalamnya **bukan pil**:
> `.ui-searchable-select-option` (dipakai komponen searchable-select dan
> dropdown custom hasil enhancer, termasuk pemilih tema),
> `.context-dropdown-option`, dan item menu aksi memakai radius sedang
> `var(--ui-radius-sm, .75rem)` dan tampil satu baris (`white-space: nowrap`,
> elipsis bila viewport sempit). Panel menu adalah kolom flex: area opsi
> menyusut dan menggulir vertikal di dalam `maxHeight` panel (diisi JS
> enhancer untuk portal), bukan terpotong overflow. Lebar panel menu portal
> enhancer (`ui-daisy-select-menu-portal`) dibatasi wajar: lebar dasar =
> lebar trigger (width inline dari JS), `min-width`
> `min(16rem, calc(100vw - 2rem))` agar label terpanjang (mis. nama tema
> "Fuchsia Expressive", ±12rem pada `--ui-font-caption` termasuk ikon
> centang dan padding) tampil utuh satu baris, dan `max-width`
> `min(24rem, calc(100vw - 2rem))` agar panel tidak pernah fullwidth —
> formula lama `min(max-content, ...)` membuat panel selalu selebar
> viewport (temuan uji browser 2026-11-28); label yang melebihi lebar
> panel terpotong elipsis. Panel non-portal komponen Blade
> (`.ui-searchable-select-menu` dengan `left: 0; right: 0`) selalu selebar
> wrapper/trigger-nya dan tidak memakai formula itu. Karena panel dapat
> lebih lebar dari trigger-nya, JS enhancer (`positionMenu`) menjepit
> `left` panel ke dalam viewport (margin 16px dari tiap tepi) sesudah
> mengukur lebar aktual panel.

---

## 4. Komponen/class yang dianjurkan

### Tombol

```html
<button class="ui-btn ui-btn-primary">Simpan</button>
<button class="ui-btn ui-btn-secondary">Batal</button>
<button class="ui-btn ui-btn-ghost">Lihat</button>
<button class="ui-btn ui-btn-success">Selesai</button>
<button class="ui-btn ui-btn-danger">Hapus</button>
```

Untuk Blade baru, prefer `<x-ui.button>` dan icon canonical:

```blade
<x-ui.button type="submit">
    <x-ui.icon name="save" size="sm" />
    Simpan
</x-ui.button>

<x-ui.button variant="danger">
    <x-ui.icon name="trash" size="sm" />
    Hapus
</x-ui.button>
```

`x-ui.icon` menggunakan SVG `currentColor`, jadi tidak membutuhkan warna icon hard-coded. Ukuran tersedia: `xs`, `sm`, `md`, `lg`, `xl`. Untuk tombol normal gunakan `size="sm"`; untuk icon standalone gunakan `md` kecuali hierarchy membutuhkan ukuran lain.

Icon dekoratif di dalam tombol berlabel dibiarkan tanpa `label`. Icon standalone harus diberi label aksesibel:

```blade
<x-ui.icon name="info" label="Informasi" />
```

### Form control

```html
<input class="ui-input">
<select class="ui-select"></select>
<textarea class="ui-textarea"></textarea>
<input readonly class="ui-input ui-input-readonly">
```

`x-ui.select` merender class `select ui-select`. Class `select` mengikuti
kontrak visual DaisyUI-compatible (ukuran `select-xs` hingga `select-xl`,
`select-ghost`, dan modifier warna semantic) tetapi tetap memakai token tema
project dan tidak menambah dependency DaisyUI. Initializer tunggal
(`initializePageSelectDropdowns()` pada scope `main[data-page]` aktif)
mengubah single-select menjadi dropdown custom berbasis JavaScript dengan
opsi searchable, hover, keyboard focus, dan tanda centang; nilai tetap
disimpan pada select asli untuk kompatibilitas form dan Livewire.
Dropdown mengikuti keadaan `disabled` select asli secara dinamis, sehingga
select yang dibuat terkunci lalu diaktifkan programatis (mis. pilihan
Bahan/Upah pemeliharaan) tetap dapat dipakai; fieldset induk tetap mengunci
kontrol secara native. Multi-select tetap memakai kontrol khusus.

Untuk single-select yang membutuhkan pencarian, gunakan komponen Blade
`<x-ui.searchable-select>` agar trigger, pencarian, opsi, keyboard focus, dan
tema tetap konsisten. Komponen ini bukan pengganti kontrol multi-select.

### Panel/card

```html
<section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow-sm">
    <header class="border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
        <h2 class="font-bold text-[var(--ui-fg-strong)]">Judul</h2>
        <p class="text-sm text-[var(--ui-fg-muted)]">Keterangan</p>
    </header>
    <div class="p-4">...</div>
</section>
```

---

## 5. Hierarki teks

```text
strong/title  -> --ui-fg-strong
normal        -> --ui-fg
muted/helper  -> --ui-fg-muted
accent/link   -> --theme-content-accent
```

Kelas `text-slate-*`, `text-gray-*`, `text-zinc-*`, `text-indigo-*`, `text-violet-*`, `text-blue-*`, `text-sky-*`, dan `text-cyan-*` masih dapat ditemukan pada legacy markup. Pada authenticated `<main>`, warna non-semantiknya sekarang diterjemahkan oleh `view-theme-hardening.css` ke token theme. Kelas tersebut **bukan pola yang boleh ditambah pada kode baru**.

---

## 6. Hover/focus theme-aware

Card hover:

```css
.card:hover {
    border-color: color-mix(in srgb, var(--theme-accent) 28%, var(--ui-line));
    background: color-mix(in srgb, var(--theme-accent-soft) 18%, var(--ui-surface-soft));
}
```

Table row:

```css
tr:hover {
    background: var(--ui-table-row-hover);
}
```

Focus form control sudah ditangani `ui-*` dan compatibility layer.

Hindari untuk surface theme-aware:

```text
hover:bg-slate-50
hover:bg-white
hover:border-slate-300
hover:bg-indigo-50
```

Legacy hover/focus/ring dengan palette neutral atau accent diterjemahkan oleh `view-theme-hardening.css`, termasuk variant ber-opacity yang sebelumnya masih dapat kembali ke warna light-only.

---

## 7. Semantic color

Success/warning/danger tetap boleh memakai emerald/amber/rose untuk makna status. Untuk background besar, blend dengan current surface:

```css
background: color-mix(in srgb, var(--ui-surface-base) 84%, #10b981); /* success */
background: color-mix(in srgb, var(--ui-surface-base) 84%, #f59e0b); /* warning */
background: color-mix(in srgb, var(--ui-surface-base) 84%, #f43f5e); /* danger */
```

Audit view global **sengaja tidak menimpa** palette semantic berikut:

```text
emerald / green          -> success
amber / yellow / orange  -> warning / attention
rose / red               -> danger / error
```

Untuk status workflow canonical yang historically memakai `sky`, `indigo`, atau `violet`, `<x-ui.status-badge>` kini memiliki marker `ui-status-badge` + `data-status`, lalu `semantic-status-colors.css` mengembalikan hue semantic dengan `color-mix()` terhadap surface/border/font theme saat ini. Jadi makna status dipertahankan tanpa membuat badge menjadi light-only atau dark-only.

`text-white`, overlay `bg-white/10..20`, dan `border-white/*` pada hero gelap/theme accent juga dipertahankan bila dibutuhkan untuk kontras. View PDF/print/template preview dan public/auth/setup yang tidak berada pada authenticated `<main>` tidak dipaksa mengikuti palette aplikasi karena warna dapat merupakan bagian dari output cetak/branding/pre-login.

---

## 8. Spacing antar panel

Panel yang berada pada level hierarchy sama harus memakai spacing konsisten.

Shared area:

```css
gap: var(--profile-section-gap);
```

Compatibility area dapat memakai ukuran lokal yang sengaja ditetapkan. Contoh Paket → Isian Manual saat ini memakai sekitar `.875rem` desktop dan `.75rem` mobile.

Jangan mencampur `mt-2`, `mt-3`, `mt-4`, `mt-6` secara acak untuk sibling panel.

---

## 9. Tailwind yang tetap dianjurkan

Gunakan Tailwind untuk:

```text
flex / grid
w-* / h-*
min-* / max-*
p-* / px-* / py-*
gap-* / space-y-*
items-* / justify-*
overflow-*
truncate
whitespace-nowrap
sm:/md:/lg:/xl:
```

Warna/surface utama tetap dari token.

---

## 10. Contract SPJ workspace

Wrapper:

```html
<div class="spj-semantic-workspace">...</div>
```

Alias yang tersedia:

```css
--spj-surface
--spj-surface-soft
--spj-surface-muted
--spj-border
--spj-border-strong
--spj-text
--spj-text-strong
--spj-text-muted
```

Gunakan alias ini untuk CSS fitur Paket agar tetap konsisten dengan profile/theme global.

---

## 11. Contract Paket SPJ terbaru

### Rincian

Tab Rincian memiliki dua panel setingkat:

```text
Rincian Transaksi
Dokumen & Template
```

Keduanya harus mempunyai card boundary sendiri. Jangan menyatukannya menjadi satu blok panjang tanpa hierarchy.

Header panel boleh membedakan intensitas accent, misalnya:

```css
background: color-mix(in srgb, var(--theme-accent) 10%, var(--spj-surface-soft));
```

untuk panel transaksi, dan accent sedikit lebih kuat untuk panel Dokumen & Template.

### Dokumen & Template

Gunakan compact list, bukan card tinggi per dokumen. Baris perlu memuat nama, metadata tipe/format, status, dan actions dengan vertical padding kecil.

### Isian Manual

Surface, font, controls, semantic panels, panel pajak, focus, readonly, dan spacing ditangani oleh `spj-package-theme-fix.css`.

### Penomoran

Card triwulan harus menggunakan current theme surface/accent untuk normal/hover/active. Jangan kembali ke `hover:bg-slate-50`.

---

## 12. Dark appearance

Gunakan token, bukan pasangan `bg-white dark:bg-slate-900` untuk surface utama.

`resources/css/dark-form-controls.css` adalah safety layer global control dark mode, termasuk Chrome autofill. `view-theme-hardening.css` bekerja setelah feature compatibility layers supaya utility legacy tidak mengembalikan surface/font ke palette light statis. `semantic-status-colors.css` kemudian hanya memulihkan perbedaan warna status workflow secara theme-safe.

---

## 13. File CSS dan tanggung jawab

Tabel ini adalah daftar **lengkap**. Daftar ini pernah tidak lengkap (13 file
cascade tidak tercatat), sehingga tetap cocokkan dengan source sebelum
mengandalkannya:

```bash
# sumber kebenaran urutan cascade
Get-Content resources/css/theme-system.css
Get-Content resources/css/app.css
```

### Entry dan base

| File | Tanggung jawab |
|---|---|
| `app.css` | Entry point CSS aplikasi |
| `app-base.css` | Base/framework |
| `human-ui.css` | Shared/legacy UI |
| `forms-standardization.css` | Fallback form legacy |
| `table-standardization.css` | Permukaan tabel canonical (material/square), termasuk token `--ui-table-row-hover` |
| `ui-generalization.css` | Generalisasi `ui-*` (termasuk komponen paginasi) — **pemilik struktur** komponen `ui-*` bersama (display/gap/padding layout/tipografi); kulitnya (border/background/color/shadow) dimiliki `token-native-components.css` (Tahap 4, 2026-11-28) |

### Theme system

| File | Tanggung jawab |
|---|---|
| `theme-system.css` | Urutan canonical cascade |
| `theme-profiles.css` | Density/radius/shadow profile — **pemilik sah** definisi kanonik seluruh token `--profile-*` (`--profile-section-gap`, `--profile-control-height`, `--profile-table-row-y`, `--profile-form-*`, `--profile-surface-*`, `--profile-header-padding-*`, `--profile-content-padding`, `--profile-sidebar-*`, `--profile-table-head-*`, `--profile-table-hover-mix`, `--profile-toolbar-*`); dua pengecualian ter-scope: geometri workspace di `spj-workspace-standardization.css` dan override kontras di `theme-accessibility.css` (lihat §3) |
| `theme-profile-components.css` | Mapping profile → components (hanya mengonsumsi token `--profile-*`; tidak mendefinisikan token sejak 2026-11-28) |
| `theme-soft-surfaces.css` | Permukaan soft |
| `theme-accessibility.css` | Focus/contrast/accessibility |
| `comfortable-text.css` | Skala teks `--text-comfort-*` |
| `full-dark.css` | Baseline dark appearance |
| `dark-theme-refinement.css` | Refinement dark |
| `dark-form-controls.css` | Dark control safety |
| `arkas-theme-profiles.css` | Profil tema ARKAS |
| `apple-theme-profiles.css` | Profil tema Apple |
| `sidebar-toggle-fix.css` | Fix toggle sidebar — saat diciutkan (≥1024px) label menu + wordmark brand disembunyikan dan logo dipusatkan (menang spesifisitas atas `display:flex !important` wordmark di lapisan dilindungi, tanpa menyentuhnya); wadah gulir sidebar `overflow-x: hidden` + label satu baris elipsis di `layout-token-native.css` |
| `minimum-font-size.css` | Baseline ukuran font minimum |

### Feature area

| File | Tanggung jawab |
|---|---|
| `token-native-components.css` | Contract `ui-*`/component tokens — **pemilik kulit** komponen `ui-*` bersama (border/background/color/box-shadow lewat token `--ui-component-*` + `--profile-*`, menang cascade atas `ui-generalization.css`); struktur dimiliki `ui-generalization.css` (Tahap 4, 2026-11-28) |
| `layout-token-native.css` | Layout token-native |
| `page-header-unified.css` | Page Header |
| `transactions-standardization.css` | Daftar/detail transaksi |
| `transaction-list-actions.css` | Aksi pada daftar transaksi |
| `transaction-detail-normalization.css` | **Dikosongkan 2026-11-28** (penghapusan CSS mati): seluruh aturannya ter-scope `main.transaction-detail-page` yang tidak pernah cocok dengan markup mana pun; `@import`-nya sudah dicabut dari `theme-system.css`, berkas menunggu `git rm` dari PC pengguna |
| `audit-report-standardization.css` | Laporan audit |
| `dashboard-standardization.css` | Dashboard |
| `spj-workspace-standardization.css` | SPJ workspace base — termasuk override geometri ter-scope `.spj-semantic-workspace` (radius kartu `.75rem`, padding konten/header `1.25rem`; token density tetap milik `theme-profiles.css`) |
| `rkas-hierarchy-tree.css` | Tree hierarki RKAS: sticky header, affordance level, penanda kelebihan belanja |
| `settings-database-standardization.css` | Pengaturan + Database Manager |
| `database-header-generalization.css` | Header Database Manager |
| `document-settings-standardization.css` | Pengaturan template/penomoran dokumen |

### Lapisan akhir (compatibility + hardening)

| File | Tanggung jawab |
|---|---|
| `spj-package-theme-fix.css` | Paket/Isian Manual/theme compatibility, compact template list, numbering hover |
| `spj-package-document-placement.css` | Pemisahan panel Rincian Transaksi vs Dokumen Template setelah DOM placement |
| `view-theme-hardening.css` | Global bridge untuk hard-coded neutral/accent background, font, border, gradient, hover/focus/ring pada authenticated views |
| `semantic-status-colors.css` | Exception semantic sesudah hardening untuk mempertahankan perbedaan workflow status canonical |
| `auth-login-standardization.css` | Scoped halaman login: split screen (panel ilustrasi gradasi + kartu kaca `backdrop-filter`), tombol solid `--theme-action-bg` (pengecualian ter-scope dari aksen-wash), kontrol tema kanan atas khusus login; input mengikuti token komponen di kedua mode |
| `public-context-standardization.css` | Scoped halaman publik/auth/setup |
| `top-progress.css` | Bilah progres atas mengikuti aksen tema |
| `header-button-unification.css` | **Lapisan paling akhir cascade.** Menyamakan header terang + tombol primary accent-wash lintas tema (keputusan desain 2026-09-27) |

JavaScript placement terkait:

```text
resources/js/spj-package-document-placement.js
```

JS tersebut hanya memindahkan section Dokumen & Template ke panel Rincian; CSS tetap berada di file CSS, bukan di JS.

---

## 14. Kapan membuat CSS baru

Buat CSS fitur baru bila:

- selector benar-benar scoped ke modul/halaman;
- markup legacy terlalu besar untuk segera dipecah;
- compatibility layer diperlukan;
- hover/focus/state tidak cukup dari primitive existing.

Nama:

```text
<feature>-standardization.css
<feature>-theme-fix.css
<feature>-placement.css
```

`view-theme-hardening.css` adalah pengecualian yang sengaja bersifat global karena scope-nya hanya authenticated `<main>` dan fungsinya sebagai migration bridge lintas-view. Jangan menambah rule feature-specific ke file tersebut. `semantic-status-colors.css` juga tidak boleh dipakai untuk dekorasi; scope-nya hanya status canonical.

---

## 15. Pola yang dilarang untuk kode baru

Untuk surface/foreground theme-aware, hindari:

```text
bg-white
bg-slate-50
bg-slate-100
text-slate-900
text-slate-800
text-slate-700
border-slate-200
border-slate-300
hover:bg-slate-50
hover:border-slate-300
bg-indigo-50
text-indigo-700
```

Hard-coded hex hanya untuk semantic khusus, branding/ilustrasi, fallback token, output print/PDF, atau kasus yang sengaja tidak mengikuti theme.

Jangan menambah emoji action atau SVG icon manual baru bila `x-ui.icon` sudah menyediakan icon yang setara.

---

## 16. Checklist sebelum commit UI

- light dan dark appearance;
- minimal dua theme/profile;
- hover/focus/active;
- readonly/disabled;
- strong/muted text terbaca;
- semantic status jelas;
- mobile width;
- hierarchy panel jelas;
- spacing sibling konsisten;
- icon action memakai `x-ui.icon` bila tersedia;
- tidak menambah hard-coded surface/accent baru;
- `npm run build` setelah CSS/JS/Blade berubah.

---

## 17. Urutan pilihan untuk kode baru

```text
1. Blade component existing (`x-ui.icon` untuk icon)
2. class ui-*
3. token CSS canonical
4. Tailwind layout/spacing/responsive
5. scoped feature CSS bila perlu
6. compatibility layer hanya untuk legacy
```
