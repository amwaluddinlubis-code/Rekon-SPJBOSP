<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="Sub Kertas Kerja"
            subtitle="Kelola definisi sub-rincian Belanja Barang dan Belanja Jasa pada Lembar Kertas Kerja untuk sekolah aktif. Definisi tersimpan di tabel Hierarki Rekening database sekolah."
            kicker="PELAPORAN PERIODIK BOSP"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.index') }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Laporan Periode</a>
        </div>

        {{-- Halaman ini memakai helper paket laravel-tabel-form-helper
             (tabel + form modal ala PBJ); CSS/JS paket dimuat khusus
             di halaman ini, tidak global. --}}
        <link rel="stylesheet" href="{{ asset('vendor/tabel-form/tabel-form.css') }}">
        <style>
            #kartu-sub-kk .crud-bantu { max-width: 100%; overflow-x: auto; }
            #kartu-sub-kk .crud-bantu input[type="search"] {
                background-color: var(--theme-accent-soft) !important;
                border: 1px solid var(--theme-accent) !important;
                color: var(--ui-fg-strong) !important;
            }
            #kartu-sub-kk .crud-bantu input[type="search"]::placeholder {
                color: var(--ui-fg-muted) !important;
                opacity: 1;
            }
            #kartu-sub-kk .crud-bantu input[type="search"]:focus-visible {
                border-color: var(--theme-accent-strong) !important;
                box-shadow: 0 0 0 3px var(--theme-accent-soft) !important;
                outline: none;
            }
            #kartu-sub-kk #sub-kk-tabel { width: 100%; }
            #kartu-sub-kk #sub-kk-tabel th,
            #kartu-sub-kk #sub-kk-tabel td { padding: 10px 12px; vertical-align: top; }
            #kartu-sub-kk #sub-kk-tabel td { overflow-wrap: break-word; }
            /* Hanya kolom teks panjang tanpa spasi yang boleh patah di
               tengah kata; kunci grup seperti "lainnya_barang" harus utuh. */
            #kartu-sub-kk #sub-kk-tabel td:nth-child(3),
            #kartu-sub-kk #sub-kk-tabel td:nth-child(4) { overflow-wrap: anywhere; }
            #kartu-sub-kk #sub-kk-tabel th:last-child,
            #kartu-sub-kk #sub-kk-tabel td:last-child { width: 130px; min-width: 130px; white-space: nowrap; }
            #kartu-sub-kk #sub-kk-tabel td:last-child form {
                display: inline-flex !important;
                margin: 0 0 0 4px;
                vertical-align: middle;
            }
            #kartu-sub-kk #sub-kk-tabel td:last-child button {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 4px;
                min-height: 32px;
                padding: 4px 6px;
                border-radius: 8px;
                font-size: 12px;
                line-height: 1.2;
                white-space: nowrap;
            }
            #kartu-sub-kk #sub-kk-tabel td:last-child button:not(.tombol) {
                background: var(--theme-accent-soft);
                border: 1px solid var(--theme-accent);
                color: var(--theme-content-accent);
            }
            #kartu-sub-kk #sub-kk-tabel td:last-child button:not(.tombol):hover {
                background: var(--theme-action-bg, var(--theme-accent-strong));
                border-color: var(--theme-action-bg, var(--theme-accent-strong));
                color: var(--theme-action-fg, #fff);
            }
            #kartu-sub-kk > form button.tombol {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                width: max-content;
                max-width: 100%;
                white-space: nowrap;
                background: var(--theme-accent-soft);
                border-color: var(--theme-accent);
                color: var(--theme-content-accent);
            }
            #kartu-sub-kk > form button.tombol:hover {
                background: var(--theme-action-bg, var(--theme-accent-strong));
                border-color: var(--theme-action-bg, var(--theme-accent-strong));
                color: var(--theme-action-fg, #fff);
            }
            #kartu-sub-kk .fm-kaki [data-fm-hapus],
            #kartu-sub-kk .mk-kartu .mk-tombol.bahaya {
                display: inline-flex !important;
                flex-direction: row !important;
                align-items: center;
                justify-content: center;
                gap: 6px;
                min-height: 40px;
                white-space: nowrap;
            }
        </style>
        <div id="wadah-toast">{!! flash_toast() !!}</div>

        <div id="kartu-sub-kk" class="rounded-2xl border border-[var(--ui-border)] bg-[var(--ui-surface)] p-4 sm:p-5">
            {!! crud_bantu([
                'id' => 'sub-kk',
                'judul' => 'Definisi Sub Kertas Kerja',
                'kolom' => [
                    ['nama' => 'parent_code', 'label' => 'Induk', 'jenis' => 'pilihan', 'opsi' => $parents, 'form_saja' => true, 'wajib' => true],
                    ['nama' => 'account_name', 'label' => 'Nama Sub', 'jenis' => 'teks', 'wajib' => true],
                    ['nama' => 'group_key', 'label' => 'Kunci Grup', 'jenis' => 'teks', 'wajib' => true, 'petunjuk' => 'Huruf kecil, angka, garis bawah; unik per induk.'],
                    ['nama' => 'match_keywords', 'label' => 'Kata Kunci Nama', 'jenis' => 'teks', 'petunjuk' => 'Pisahkan dengan koma. Kosongkan untuk baris Lainnya.'],
                    ['nama' => 'match_codes', 'label' => 'Kode / Awalan Kode', 'jenis' => 'teks', 'petunjuk' => 'Pisahkan dengan koma; dicocokkan sebagai awalan kode rekening rincian.'],
                    ['nama' => 'sort_order', 'label' => 'Urutan Tampil', 'jenis' => 'angka', 'wajib' => true],
                    ['nama' => 'check_order', 'label' => 'Urutan Periksa', 'jenis' => 'angka', 'wajib' => true],
                ],
                'baris' => $rows,
                'grup_dari' => 'parent_code',
                'grup_label' => fn ($nilai) => $parents[$nilai] ?? (string) $nilai,
                'aksi' => route('spj.periodic-reports.kk-groups.store'),
                'aksi_hapus' => url('/laporan-periode/grup-kertas-kerja/hapus/__ID__'),
                'konfirmasi_hapus' => 'Hapus definisi sub ini?',
                'tambah' => 'Tambah Definisi',
                'cari' => 'Cari definisi sub…',
                'paginasi' => 25,
                'kosong' => 'Belum ada definisi sub.',
            ]) !!}

            <script>
                // This helper select already has its own searchable control.
                document.querySelectorAll('#kartu-sub-kk select[data-select-cari]').forEach((select) => {
                    select.setAttribute('data-native-select', '');
                });
            </script>

            <form method="post" action="{{ route('spj.periodic-reports.kk-groups.reset') }}" data-konfirmasi="Hapus semua definisi dan kembalikan ke sembilan definisi bawaan?" style="margin-top:14px">
                @csrf
                <button type="submit" class="tombol abu kecil">Kembalikan ke Bawaan</button>
            </form>
        </div>

        @include('tabel-form::modal_konfirmasi')
        <script src="{{ asset('vendor/tabel-form/paginasi.js') }}"></script>
        <script src="{{ asset('vendor/tabel-form/form-modal.js') }}"></script>
        <script src="{{ asset('vendor/tabel-form/select-cari.js') }}"></script>
        <script src="{{ asset('vendor/tabel-form/uang.js') }}"></script>
        <script src="{{ asset('vendor/tabel-form/tanggal.js') }}"></script>
    </div>
</x-layouts.tailwind-app>
