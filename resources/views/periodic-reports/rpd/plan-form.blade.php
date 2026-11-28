<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="{{ $plan ? 'Ubah Rencana Belanja' : 'Susun Rencana Belanja' }}"
            subtitle="Item di bawah ini menjadi satu baris rencana. Jumlah tiap item masih dapat diubah, item dapat dihapus, dan item lain dapat ditambahkan lewat Tambah Item Lagi. Isi rincian belanjanya secara manual — satu pembelian dapat menggabungkan beberapa item anggaran — lalu lengkapi penerima dan cara bayar."
            kicker="RPD PENGAJUAN {{ $document->quarter_label }}"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Dokumen RPD</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>

        <form method="POST" action="{{ $plan ? route('spj.periodic-reports.rpd.plan-update', [$document->id, $plan->id]) : route('spj.periodic-reports.rpd.plan-store', $document->id) }}" class="space-y-6">
            @csrf

            <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                <div class="border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                    <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Item Terpilih</h3>
                    <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Kategori baris rencana: <strong>{{ $categories[$categoryKey]['no'] }} {{ $categories[$categoryKey]['name'] }}</strong> (ditentukan ulang dari item terpilih saat disimpan; kategori campuran mengikuti item beralokasi terbesar). Jlh Rencana tidak boleh melebihi Sisa item.</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                <th class="px-4 py-2.5">Item Anggaran</th>
                                <th class="px-4 py-2.5">Kategori</th>
                                <th class="px-4 py-2.5 text-right">Harga Satuan</th>
                                <th class="px-4 py-2.5 text-right">Jlh Rencana</th>
                                <th class="px-4 py-2.5 text-right">Total</th>
                                <th class="px-4 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--ui-line)]">
                            @foreach($stagedItems as $staged)
                                <tr class="baris-item" data-harga="{{ (int) $staged['unit_price'] }}" data-sisa-item="{{ $staged['available_qty'] !== null ? rtrim(rtrim(number_format(max(0, $staged['available_qty']), 2, '.', ''), '0'), '.') : '' }}">
                                    <td class="px-4 py-3">
                                        <p class="font-semibold text-[var(--ui-fg-strong)]">{{ $staged['description'] }}</p>
                                        <p class="text-xs text-[var(--ui-fg-muted)]">{{ $staged['account_code'] }} · {{ $staged['account_name'] }}</p>
                                        <p class="text-xs text-[var(--ui-fg-muted)]">Sisa: @if($staged['available_qty'] !== null){{ rtrim(rtrim(number_format(max(0, $staged['available_qty']), 2, ',', '.'), '0'), ',') }} {{ $staged['unit'] }}@else Rp {{ number_format(max(0, $staged['available']), 0, ',', '.') }}@endif</p>
                                        <input type="hidden" name="pilih[]" value="{{ $staged['source_rapbs_id'] }}">
                                    </td>
                                    <td class="px-4 py-3">{{ $categories[$staged['category_key']]['name'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ $staged['unit_price'] > 0 ? number_format($staged['unit_price'], 0, ',', '.') : '—' }}</td>
                                    <td class="px-4 py-3 text-right">
                                        @if($staged['unit_price'] > 0)
                                            <input type="number" name="volume[{{ $staged['source_rapbs_id'] }}]" value="{{ rtrim(rtrim(number_format($staged['volume'], 2, '.', ''), '0'), '.') }}" min="0" step="any" class="isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                            <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $staged['unit'] }}</span>
                                            <span class="peringatan-sisa-item block text-xs font-semibold text-red-600 hidden"></span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        @if($staged['unit_price'] > 0)
                                            <span class="total-baris font-semibold">{{ number_format($staged['amount'], 0, ',', '.') }}</span>
                                        @else
                                            <input type="number" name="jumlah[{{ $staged['source_rapbs_id'] }}]" value="{{ (int) $staged['amount'] }}" min="0" step="1" class="isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button type="button" class="tombol-hapus-baris text-sm font-semibold text-red-600 hover:underline">Hapus</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)]">
                                <td colspan="4" class="px-4 py-3 text-right font-bold">Jumlah (otomatis dari item terpilih)</td>
                                <td class="px-4 py-3 text-right font-bold" id="jumlah-otomatis">Rp {{ number_format(collect($stagedItems)->sum('amount'), 0, ',', '.') }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            @if($moreCandidates !== [])
                <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                        <div>
                            <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Tambah Item Lagi</h3>
                            <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Masih ada item lain yang ingin digabungkan ke rencana ini? Buka pemilihnya — tampil sebagai modal seperti pemilih Tambah utama — lalu centang dan isi jumlahnya; item terpilih ikut tersimpan saat klik Simpan.</p>
                        </div>
                        <x-ui.button type="button" variant="secondary" id="tombol-tambah-item">+ Tambah Item</x-ui.button>
                    </div>
                    <div id="ringkasan-tambahan" class="px-4 py-3 text-sm text-[var(--ui-fg-muted)]">Belum ada item tambahan.</div>
                </section>

                {{-- Pemilih tambah item (modal, sama seperti pemilih Tambah utama). --}}
                <div id="modal-tambah-item" class="fixed inset-0 z-50 hidden items-start justify-center overflow-y-auto bg-black/50 p-4 sm:p-8">
                    <div class="w-full max-w-6xl rounded-xl bg-[var(--ui-surface-base)] shadow-xl">
                        <div class="flex items-start justify-between gap-3 border-b border-[var(--ui-line)] px-5 py-4">
                            <div>
                                <h3 class="text-base font-bold text-[var(--ui-fg-strong)]">Pilih Item Belanja</h3>
                                <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Sisa adalah sisa JUMLAH item: volume rencana triwulan dikurangi yang sudah terealisasi di BKU dan sudah dialokasikan rencana lain (dihitung dari sisa rupiah ÷ harga satuan). Isi Jlh Rencana; Total terhitung dari harga satuan dan tidak boleh melebihi sisa.</p>
                            </div>
                            <button type="button" id="tutup-tambah-item" class="text-xl leading-none text-[var(--ui-fg-muted)] hover:text-[var(--ui-fg-strong)]" aria-label="Tutup">×</button>
                        </div>
                        <div class="border-b border-[var(--ui-line)] px-5 py-3">
                            <input type="search" id="cari-item-tambah" placeholder="Cari item… ketik nama barang, kode rekening, atau kegiatan" class="w-full rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2 text-sm" autocomplete="off">
                            <p id="info-cari-tambah" class="mt-1.5 hidden text-xs text-[var(--ui-fg-muted)]"></p>
                        </div>
                        <div class="max-h-[60vh] overflow-y-auto">
                            <table class="w-full text-sm" data-pagination="none">
                                <thead class="sticky top-0 bg-[var(--ui-surface-soft)]">
                                    <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                        <th class="px-4 py-2.5">Item Anggaran</th>
                                        <th class="px-4 py-2.5">Kategori</th>
                                        <th class="px-4 py-2.5 text-right">Sisa</th>
                                        <th class="px-4 py-2.5 text-right">Harga Satuan</th>
                                        <th class="px-4 py-2.5 text-right">Jlh Rencana</th>
                                        <th class="px-4 py-2.5 text-right">Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-[var(--ui-line)]">
                                    @foreach($moreCandidates as $candidate)
                                        @php($habis = $candidate['available'] <= 0)
                                        <tr class="baris-tambah {{ $habis ? 'opacity-50' : '' }}" data-harga="{{ (int) $candidate['unit_price'] }}" data-sisa-item="{{ $candidate['available_qty'] !== null ? rtrim(rtrim(number_format(max(0, $candidate['available_qty']), 2, '.', ''), '0'), '.') : '' }}">
                                            <td class="px-4 py-3">
                                                <label class="flex items-start gap-2">
                                                    @unless($habis)
                                                        <input type="checkbox" name="pilih[]" value="{{ $candidate['source_rapbs_id'] }}" class="kotak-tambah mt-0.5 h-4 w-4 shrink-0">
                                                    @endunless
                                                    <span>
                                                        <span class="nama-item-tambah block font-semibold text-[var(--ui-fg-strong)]">{{ $candidate['description'] }}</span>
                                                        <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $candidate['account_code'] }} · {{ $candidate['account_name'] }}@if($candidate['activity_name']) · {{ $candidate['activity_name'] }}@endif</span>
                                                    </span>
                                                </label>
                                            </td>
                                            <td class="px-4 py-3">{{ $categories[$candidate['category_key']]['name'] }}</td>
                                            <td class="px-4 py-3 text-right font-semibold">@if($candidate['available_qty'] !== null){{ rtrim(rtrim(number_format(max(0, $candidate['available_qty']), 2, ',', '.'), '0'), ',') }}@if($candidate['unit'])<span class="satuan-item-tambah block text-xs font-normal text-[var(--ui-fg-muted)]">{{ $candidate['unit'] }}</span>@endif@else—@endif@if($habis)<span class="block text-xs font-normal text-[var(--ui-fg-muted)]">Habis / sudah terpakai</span>@endif</td>
                                            <td class="px-4 py-3 text-right">{{ $candidate['unit_price'] > 0 ? number_format($candidate['unit_price'], 0, ',', '.') : '—' }}</td>
                                            <td class="px-4 py-3 text-right">
                                                @unless($habis)
                                                    @if($candidate['unit_price'] > 0)
                                                        <input type="number" name="volume[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="any" class="isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                                        <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $candidate['unit'] }}</span>
                                                        <span class="peringatan-sisa-item block text-xs font-semibold text-red-600 hidden"></span>
                                                    @else
                                                        <span class="text-xs text-[var(--ui-fg-muted)]">Isi total di kanan</span>
                                                    @endif
                                                @endunless
                                            </td>
                                            <td class="px-4 py-3 text-right">
                                                @unless($habis)
                                                    @if($candidate['unit_price'] > 0)
                                                        <span class="total-baris font-semibold">0</span>
                                                    @else
                                                        <input type="number" name="jumlah[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="1" class="isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                                    @endif
                                                @endunless
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <p id="pesan-cari-kosong-tambah" class="hidden px-5 py-6 text-sm text-[var(--ui-fg-muted)]">Tidak ada item yang cocok dengan pencarian.</p>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] px-5 py-4">
                            <p class="text-sm">Total tambahan: <strong id="total-tambahan">Rp 0</strong></p>
                            <div class="flex gap-2">
                                <x-ui.button type="button" id="selesai-tambah-item">Selesai</x-ui.button>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
                <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Isian Baris Rencana</h3>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <x-ui.field label="Rincian Belanja" name="description" hint="Tulis uraian pembelian sebagaimana akan tercetak pada format dinas.">
                        <x-ui.input name="description" required maxlength="255" value="{{ $plan?->description }}" placeholder="Mis. Pembelian ATK dan Konsumsi Rapat" />
                    </x-ui.field>
                    <x-ui.field label="Cara Bayar" name="payment_type">
                        <x-ui.select name="payment_type">
                            <option value="non_tunai" @selected($defaultPayment === 'non_tunai')>Non Tunai</option>
                            <option value="tunai" @selected($defaultPayment === 'tunai')>Tunai</option>
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Nomor VA / Rekening Penerima" name="recipient_account_number" hint="Kolom oranye pada format dinas. Wajib untuk pembayaran Non Tunai.">
                        <x-ui.input name="recipient_account_number" class="isian-nomor-rekening" maxlength="80" value="{{ $plan?->recipient_account_number }}" />
                    </x-ui.field>
                    <x-ui.field label="Nama Rekening Penerima" name="recipient_account_name" hint="Kolom oranye pada format dinas. Nama yang pernah dipakai akan diingat nomor rekeningnya.">
                        <x-ui.input name="recipient_account_name" class="isian-nama-penerima" maxlength="255" value="{{ $plan?->recipient_account_name }}" list="daftar-penerima" />
                    </x-ui.field>
                </div>
                <datalist id="daftar-penerima">
                    @foreach($recipients as $recipient)
                        <option value="{{ $recipient->name }}" data-nomor="{{ $recipient->account_number }}"></option>
                    @endforeach
                </datalist>
                <div class="mt-5 flex flex-wrap gap-2">
                    <x-ui.button type="submit">Simpan</x-ui.button>
                    <x-ui.button variant="secondary" :href="route('spj.periodic-reports.rpd.show', $document->id)">Batal</x-ui.button>
                </div>
            </section>
        </form>
    </div>

    <script>
        function formatAngka(n) { return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function hitungBaris(row) {
            var harga = Number(row.dataset.harga || 0);
            var volumeInput = row.querySelector('.isian-volume');
            var jumlahInput = row.querySelector('.isian-jumlah');
            var totalEl = row.querySelector('.total-baris');
            var total = 0;
            if (harga > 0 && volumeInput) {
                total = Number(volumeInput.value || 0) * harga;
                if (totalEl) { totalEl.textContent = formatAngka(total); }
                var peringatan = row.querySelector('.peringatan-sisa-item');
                if (peringatan) {
                    var sisaItem = row.dataset.sisaItem === '' || row.dataset.sisaItem === undefined ? null : Number(row.dataset.sisaItem);
                    var melebihiItem = sisaItem !== null && Number(volumeInput.value || 0) > sisaItem + 0.000001;
                    peringatan.classList.toggle('hidden', !melebihiItem);
                    if (melebihiItem) {
                        peringatan.textContent = 'Melebihi sisa item (' + sisaItem.toLocaleString('id-ID', { maximumFractionDigits: 2 }) + ')';
                    }
                }
            } else if (jumlahInput) {
                total = Number(jumlahInput.value || 0);
            }
            return total;
        }
        function segarkanJumlah() {
            var grand = 0;
            document.querySelectorAll('.baris-item').forEach(function (row) { grand += hitungBaris(row); });
            var tambahan = 0;
            var ringkasan = [];
            document.querySelectorAll('.baris-tambah').forEach(function (row) {
                var total = hitungBaris(row);
                var box = row.querySelector('.kotak-tambah');
                if (box && box.checked && total > 0) {
                    tambahan += total;
                    var nama = row.querySelector('.nama-item-tambah');
                    var volumeInput = row.querySelector('.isian-volume');
                    var satuan = row.querySelector('.satuan-item-tambah');
                    var keterangan = nama ? nama.textContent.trim() : 'Item';
                    if (volumeInput) {
                        keterangan += ' — ' + Number(volumeInput.value || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 }) + (satuan ? ' ' + satuan.textContent.trim() : '') + ' = ';
                    } else {
                        keterangan += ' — ';
                    }
                    ringkasan.push(keterangan + 'Rp ' + formatAngka(total));
                }
            });
            grand += tambahan;
            var el = document.getElementById('jumlah-otomatis');
            if (el) { el.textContent = 'Rp ' + formatAngka(grand); }
            var totalTambahan = document.getElementById('total-tambahan');
            if (totalTambahan) { totalTambahan.textContent = 'Rp ' + formatAngka(tambahan); }
            var wadahRingkasan = document.getElementById('ringkasan-tambahan');
            if (wadahRingkasan) {
                wadahRingkasan.innerHTML = '';
                if (ringkasan.length === 0) {
                    wadahRingkasan.textContent = 'Belum ada item tambahan.';
                } else {
                    var judul = document.createElement('p');
                    judul.className = 'font-semibold text-[var(--ui-fg-strong)]';
                    judul.textContent = 'Item tambahan terpilih:';
                    wadahRingkasan.appendChild(judul);
                    ringkasan.forEach(function (teks) {
                        var baris = document.createElement('p');
                        baris.textContent = '• ' + teks;
                        wadahRingkasan.appendChild(baris);
                    });
                }
            }
        }
        // Centang mengikuti isian HANYA saat pengguna mengetik jumlah;
        // klik centang manual tidak boleh dibatalkan oleh hitung ulang.
        document.querySelectorAll('.isian-volume, .isian-jumlah').forEach(function (input) {
            input.addEventListener('input', function () {
                var row = input.closest('tr');
                var box = row ? row.querySelector('.kotak-tambah') : null;
                if (box) { box.checked = hitungBaris(row) > 0; }
                segarkanJumlah();
            });
        });
        document.querySelectorAll('.kotak-tambah').forEach(function (box) {
            box.addEventListener('change', function () {
                if (!box.checked) {
                    var row = box.closest('tr');
                    var v = row.querySelector('.isian-volume');
                    var j = row.querySelector('.isian-jumlah');
                    if (v) { v.value = 0; }
                    if (j) { j.value = 0; }
                }
                segarkanJumlah();
            });
        });
        document.querySelectorAll('.tombol-hapus-baris').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var row = btn.closest('tr');
                if (row) { row.remove(); }
                segarkanJumlah();
            });
        });
        // Modal Tambah Item Lagi, mengikuti pola modal pemilih utama.
        var modalTambah = document.getElementById('modal-tambah-item');
        if (modalTambah) {
            function bukaTambah() { modalTambah.classList.remove('hidden'); modalTambah.classList.add('flex'); }
            function tutupTambah() { modalTambah.classList.add('hidden'); modalTambah.classList.remove('flex'); }
            document.getElementById('tombol-tambah-item').addEventListener('click', bukaTambah);
            document.getElementById('tutup-tambah-item').addEventListener('click', tutupTambah);
            document.getElementById('selesai-tambah-item').addEventListener('click', tutupTambah);
            modalTambah.addEventListener('click', function (e) { if (e.target === modalTambah) { tutupTambah(); } });
        }
        // Pencarian item pada modal tambah: saring baris menurut
        // nama/kode/kegiatan tanpa memuat ulang halaman.
        var cariTambah = document.getElementById('cari-item-tambah');
        if (cariTambah) {
            cariTambah.addEventListener('input', function () {
                var kata = cariTambah.value.trim().toLowerCase();
                var baris = document.querySelectorAll('#modal-tambah-item tbody tr');
                var tampil = 0;
                baris.forEach(function (row) {
                    var cocok = kata === '' || row.textContent.toLowerCase().includes(kata);
                    row.style.display = cocok ? '' : 'none';
                    if (cocok) { tampil += 1; }
                });
                var info = document.getElementById('info-cari-tambah');
                if (info) {
                    info.classList.toggle('hidden', kata === '');
                    info.textContent = 'Menampilkan ' + tampil + ' dari ' + baris.length + ' item';
                }
                var kosong = document.getElementById('pesan-cari-kosong-tambah');
                if (kosong) { kosong.classList.toggle('hidden', tampil !== 0); }
            });
        }
        segarkanJumlah();

        // Memilih nama penerima yang sudah dikenal mengisi nomor rekeningnya.
        document.querySelectorAll('.isian-nama-penerima').forEach(function (input) {
            input.addEventListener('change', function () {
                var option = document.querySelector('#daftar-penerima option[value="' + CSS.escape(input.value) + '"]');
                if (!option) { return; }
                var form = input.closest('form');
                var nomor = form ? form.querySelector('.isian-nomor-rekening') : null;
                if (nomor && !nomor.value) { nomor.value = option.dataset.nomor || ''; }
            });
        });
    </script>
</x-layouts.tailwind-app>
