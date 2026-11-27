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
            /* Penyesuaian khusus halaman ini: ukuran huruf tabel helper
               sedikit lebih besar dari bawaan paket dan sel teks panjang
               (kata kunci/kode) boleh patah di tengah kata bila sempit. */
            #kartu-sub-kk table.tf-tabel { font-size: 12.5px; }
            #kartu-sub-kk table.tf-tabel td { overflow-wrap: anywhere; }
            /* Sel aksi satu baris: tombol Ubah/Hapus berdampingan agar
               baris tabel tidak tinggi. */
            #kartu-sub-kk table.tf-tabel td:last-child { white-space: nowrap; overflow-wrap: normal; }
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
